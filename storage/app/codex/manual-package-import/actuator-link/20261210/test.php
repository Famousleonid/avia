<?php
$r=__DIR__;$root=dirname($r,6);
require $root.'/vendor/autoload.php';$app=require $root.'/bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
$cfg=['driver'=>'mysql','host'=>'127.0.0.1','port'=>3308,'database'=>'codex_actuator_link_testing','username'=>'root','password'=>'','charset'=>'utf8mb4','collation'=>'utf8mb4_unicode_ci','prefix'=>'','strict'=>true];
$pdo=new PDO('mysql:host=127.0.0.1;port=3308;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::MYSQL_ATTR_MULTI_STATEMENTS=>true]);
$pdo->exec('CREATE DATABASE IF NOT EXISTS codex_actuator_link_testing CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');$pdo->exec('USE codex_actuator_link_testing');
config(['database.default'=>'mysql','database.connections.mysql'=>$cfg]);DB::purge('mysql');
$d=json_decode(file_get_contents($r.'/preparation-snapshot.json'),true);$tables=array_keys($d['schema']);
function seed(){global $pdo,$d,$tables;
 $pdo->exec('SET FOREIGN_KEY_CHECKS=0');foreach(array_reverse($tables) as $t)$pdo->exec("DROP TABLE IF EXISTS `$t`");
 foreach($d['schema'] as $t=>$ddl)$pdo->exec($ddl[0]['Create Table']);
 $rows=['manuals'=>$d['manuals'],'components'=>$d['parts'],'manual_part_groups'=>[],'manual_part_group_options'=>[],'manual_part_group_coverages'=>[]];
 foreach($d['groups'] as $g){foreach($g['options'] as $o){foreach($o['coverages'] as $c)$rows['manual_part_group_coverages'][]=$c;unset($o['coverages']);$rows['manual_part_group_options'][]=$o;}unset($g['options']);$rows['manual_part_groups'][]=$g;}
 foreach($rows as $t=>$rs){$cols=$pdo->query("SHOW COLUMNS FROM `$t`")->fetchAll(PDO::FETCH_ASSOC);$allowed=[];foreach($cols as $c)if(!str_contains($c['Extra'],'GENERATED'))$allowed[]=$c['Field'];
 foreach($rs as $row){$row=array_intersect_key($row,array_flip($allowed));foreach($row as $k=>&$v){if(is_array($v))$v=json_encode($v);elseif(is_bool($v))$v=(int)$v;elseif(is_string($v)&&preg_match('/^\d{4}-\d{2}-\d{2}T/',$v))$v=substr(str_replace('T',' ',$v),0,19);}unset($v);$st=$pdo->prepare("INSERT INTO `$t` (`".implode('`,`',array_keys($row)).'`) VALUES ('.implode(',',array_fill(0,count($row),'?')).')');$st->execute(array_values($row));}}
 $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
}
$checks=[];
function ok($v,$name){global $checks;if(!$v)throw new Exception('FAIL: '.$name);$checks[]=$name;}
function runSql($file){global $pdo;$st=$pdo->query(file_get_contents($file));$out=[];do{if($st->columnCount())foreach($st->fetchAll(PDO::FETCH_ASSOC) as $row)$out[]=$row;}while($st->nextRowset());return $out;}
function state(){global $pdo,$tables;$s=[];foreach($tables as $t)$s[$t]=$pdo->query("SELECT * FROM `$t` ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);return $s;}
$file=$r.'/32-18-41_32-18-42_20261210_v01_import.sql';
seed();$before=state();$result=runSql($file);ok(str_starts_with(end($result)['final_status']??'','SUCCESS'),'raw SQL imports');$after=state();
ok($before['manuals']===$after['manuals']&&$before['components']===$after['components'],'all Parts/manual identities and flags unchanged');
foreach(['manual_part_groups'=>2,'manual_part_group_options'=>2,'manual_part_group_coverages'=>44] as $t=>$added){ok(count($after[$t])-count($before[$t])===$added,"$t exact additions");foreach($before[$t] as $row)ok(in_array($row,$after[$t],true),"$t existing ID ".$row['id'].' preserved');}
$verify=runSql($r.'/32-18-41_32-18-42_20261210_v01_verify.sql');foreach($verify as $row)ok((int)$row['passed']===1,'verify '.$row['stage']);
runSql($file);ok(state()===$after,'repeat byte-identical persisted state');
foreach(['prl','ndt','cad','stress','paint','bushing'] as $scope){app(App\Services\PartVariantGrouping::class)->explicitKeys([145,159],$scope);ok(true,'runtime conflict gate '.$scope);}
$groups=App\Models\ManualPartGroup::whereIn('manual_id',[145,159])->with('options.coverages')->get()->keyBy('id');$options=$groups->flatMap(fn($g)=>$g->options)->keyBy('id');
$resolver=app(App\Services\PartGroupCoverageResolver::class);$families=$resolver->bundleIplFamiliesForManuals([145,159],$groups);$expand=new ReflectionMethod($resolver,'expandBundleMember');$expand->setAccessible(true);
$runtime=[];
foreach(['lh'=>[18133,18366,18368],'rh'=>[18134,18365,18367]] as $side=>$ids){$g=$groups->firstWhere('code','m145-actuator-'.$side.'-32-18-42');$o=$g->options->first();$expected=[];
 foreach($d['parts'] as $p)if($p['manual_id']==159&&!in_array($p['id'],[18394,18395,$ids[1],$ids[2]]))$expected[$p['id']]=in_array($p['id'],[18369,18370,18379,18380,18388,18389,18401,18402,18403,18404,18405])?2:1;
 $expected[$ids[0]]=1;
 foreach(['prl','ndt','cad','stress','paint'] as $scope)foreach([1,2] as $qty){$cov=[];foreach($o->coverages as $m){$args=[&$cov,$m,$qty,$scope,'ASSY '.$o->part_number,$g,$o,$groups,$options,[$o->id=>true],$families,[],false,[]];$expand->invokeArgs($resolver,$args);}
 $actual=[];foreach($cov as $id=>$v)if($v['covered_qty']<PHP_INT_MAX)$actual[$id]=$v['covered_qty'];ksort($actual);$want=array_map(fn($v)=>$v*$qty,$expected);ksort($want);
 if($actual!==$want)file_put_contents($r.'/coverage-debug.json',json_encode(compact('actual','want'),JSON_PRETTY_PRINT));
 ok($actual===$want,"$side $scope quantity $qty exact 40 children plus head");foreach([18394,18395,$ids[1],$ids[2]] as $absent)ok(!isset($cov[$absent]),"$side $scope qty$qty excludes $absent");$runtime[$side][$scope][$qty]=$cov;}
}
file_put_contents($r.'/runtime-coverage.json',json_encode($runtime,JSON_PRETTY_PRINT));
$pdo->exec('DROP TABLE IF EXISTS tdrs');$pdo->exec('CREATE TABLE tdrs(id BIGINT PRIMARY KEY,workorder_id BIGINT,order_component_id BIGINT NULL,order_component_assembly_id BIGINT NULL,qty INT,deleted_at TIMESTAMP NULL)');
$wo=new App\Models\Workorder();$wo->id=999999;
$infer=new ReflectionMethod($resolver,'inferSelectionsFromTdrs');$infer->setAccessible(true);
$prlInfer=new ReflectionMethod($resolver,'inferPrlSelections');$prlInfer->setAccessible(true);
foreach(['lh'=>18133,'rh'=>18134] as $side=>$head)foreach([1,2] as $qty){$pdo->exec('DELETE FROM tdrs');$pdo->exec("INSERT INTO tdrs(id,workorder_id,order_component_id,qty) VALUES(1,999999,$head,$qty)");$selection=$infer->invoke($resolver,$wo,$groups,[]);$g=$groups->firstWhere('code','m145-actuator-'.$side.'-32-18-42');ok(count($selection)===1&&$selection[$g->id]['option_id']===$g->options->first()->id&&$selection[$g->id]['qty']===$qty,"TDR purchase selects only $side qty$qty");$order=new App\Models\Tdr();$order->order_component_id=$head;$order->qty=$qty;$prl=$prlInfer->invoke($resolver,collect([$order]),[],$groups,[]);ok($prl===$selection,"PRL purchase selects only $side qty$qty");}
$pdo->exec('DELETE FROM tdrs');ok($infer->invoke($resolver,$wo,$groups,[])===[],'no order does not activate actuator coverage');
// Guard failures must leave every persisted row unchanged, including successful writes earlier in the transaction.
foreach(['identity'=>"UPDATE components SET part_number='WRONG' WHERE id=18133",'composition'=>"UPDATE manual_part_group_coverages SET qty=99 WHERE id=23462",'managed'=>"UPDATE manual_part_groups SET name='Unexpected' WHERE code='m145-actuator-rh-32-18-42'"] as $case=>$mutation){seed();if($case==='managed')runSql($file);$pdo->exec($mutation);$base=state();$res=runSql($file);ok(str_starts_with(end($res)['final_status'],'ROLLED BACK'),$case.' rejected');ok(state()===$base,$case.' atomic unchanged');}
// Conflicting alternative groups, including bushing-only overlap; deleted/disjoint reuse is valid.
foreach(['overlap','bushing','disjoint','deleted'] as $case){seed();$scope1=$case==='bushing'?'["ndt"]':'["ndt"]';$scope2=$case==='disjoint'?'["cad"]':'["ndt"]';$type=$case==='bushing'?'oversize':'alternative_pn';
 foreach([1,2] as $n){$st=$pdo->prepare('INSERT INTO manual_part_groups(manual_id,code,name,behavior,type,applies_to,deleted_at) VALUES(145,?,?,\'choose_one\',?,?,?)');$st->execute(['test-'.$n,'test',$type,$n===1?$scope1:$scope2,$case==='deleted'&&$n===2?'2026-01-01 00:00:00':null]);$gid=$pdo->lastInsertId();$pdo->exec("INSERT INTO manual_part_group_options(manual_part_group_id,component_id,part_number,ipl_num,label) VALUES($gid,18135,'test','test','test')");}
 $base=state();$res=runSql($file);$blocked=in_array($case,['overlap','bushing']);ok(str_starts_with(end($res)['final_status'],$blocked?'ROLLED BACK':'SUCCESS'),'conflict case '.$case);if($blocked)ok(state()===$base,'conflict rollback '.$case);
}
seed();runSql($file);
file_put_contents($r.'/test-results.json',json_encode(['passed'=>count($checks),'checks'=>$checks,'status'=>'PASS'],JSON_PRETTY_PRINT));echo count($checks)." checks PASS\n";
