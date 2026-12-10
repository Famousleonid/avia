<?php
declare(strict_types=1);
require dirname(__DIR__,6).'/vendor/autoload.php';
$app=require dirname(__DIR__,6).'/bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.connections.mysql.host'=>'127.0.0.1','database.connections.mysql.port'=>33318,'database.connections.mysql.database'=>'mysql','database.connections.mysql.username'=>'root','database.connections.mysql.password'=>'']);Illuminate\Support\Facades\DB::purge('mysql');
$cfg=config('database.connections.mysql');if(!in_array($cfg['host'],['localhost','127.0.0.1','::1'],true))throw new RuntimeException('Local only');
$pdo=Illuminate\Support\Facades\DB::connection('mysql')->getPdo();$original=$pdo->query('SELECT DATABASE()')->fetchColumn();
$scratch='avia_m39_review_'.bin2hex(random_bytes(4));$pdo->exec('CREATE DATABASE `'.$scratch.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db=new PDO('mysql:host='.$cfg['host'].';port='.($cfg['port']??3306).';dbname='.$scratch.';charset=utf8mb4',$cfg['username'],$cfg['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>true,PDO::MYSQL_ATTR_MULTI_STATEMENTS=>true]);
function raw($db,$sql){$s=$db->query($sql);$rows=[];do{if($s->columnCount())$rows=array_merge($rows,$s->fetchAll(PDO::FETCH_ASSOC));}while($s->nextRowset());return $rows;}
function result($rows){foreach($rows as $r)if(isset($r['final_status']))return $r['final_status'];return 'NONE';}
function ck($b,$m){if(!$b)throw new RuntimeException($m);}
function digest($db,$tables){$a=[];foreach($tables as $t)$a[$t]=$db->query('SELECT * FROM `'.$t.'` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);return hash('sha256',json_encode($a));}
function load($f){return json_decode(file_get_contents(__DIR__.'/'.$f),true,512,JSON_THROW_ON_ERROR);}
function insert($db,$table,$row){unset($row['active_ipl_num']);$cols=array_keys($row);$db->prepare('INSERT INTO `'.$table.'` (`'.implode('`,`',$cols).'`) VALUES ('.implode(',',array_fill(0,count($cols),'?')).')')->execute(array_values($row));}
$report=['result'=>'FAIL','production_modified'=>false,'working_database_modified'=>false];
try{
 $s=load('production-11.json');$schemas=$s['schema'];
 foreach($schemas as $t=>$schema){$ddl=preg_replace('/^  CONSTRAINT[^\n]+\n?/m','',$schema[0]['Create Table']);$ddl=preg_replace('/,\n\)/',"\n)",$ddl);$db->exec($ddl);}
 insert($db,'manuals',$s['manual']);
 foreach($s['data'] as $t=>$rows)foreach($rows as $row)insert($db,$t,$row);
 foreach($s['units'] as $u)insert($db,'units',$u);
 $db->exec("INSERT INTO manuals(id,number,title) VALUES(9999,'UNRELATED','Preserve')");$db->exec("INSERT INTO components(manual_id,part_number,name,ipl_num,kit) VALUES(9999,'UNRELATED','Preserve','1-1',1)");
 $tables=array_keys($schemas);$sql=file_get_contents(__DIR__.'/32-11-03_20261205_v01_import.sql');$verify=file_get_contents(__DIR__.'/32-11-03_20261205_v01_verify.sql');

 $baseline=digest($db,$tables);
 $rows=raw($db,$sql);$first=result($rows);$report['first']=$first;
 if(strpos($first,'SUCCESS')!==0){$report['failed_rows']=array_values(array_filter($rows,fn($r)=>in_array($r['result']??'', ['REVIEW','POSTFLIGHT_FAILED','FAIL'])||isset($r['existing_values'])));throw new RuntimeException('Initial import failed');}
 $audit=raw($db,$verify);foreach($audit as $r)if(isset($r['result']))ck($r['result']==='PASS','Audit '.json_encode($r));
 $after=digest($db,$tables);$again=raw($db,$sql);ck(strpos(result($again),'SUCCESS')===0,'Repeat status');ck($after===digest($db,$tables),'Repeat differs');
 $report['positive']=['raw_import'=>true,'select_checks'=>count($audit),'repeat_identical'=>true];
 $conn=Illuminate\Support\Facades\DB::connection('mysql');$conn->getPdo()->exec('USE `'.$scratch.'`');$conn->setDatabaseName($scratch);
 foreach(['prl','ndt','cad','stress','paint','bushing'] as $scope)app(App\Services\PartVariantGrouping::class)->explicitKeys([11],$scope);
 $report['six_scope_resolver']='PASS';
 $groups=App\Models\ManualPartGroup::where('manual_id',11)->with('options.coverages')->get();
 $svc=app(App\Services\PartGroupCoverageResolver::class);$families=$svc->bundleIplFamiliesForManuals([11],$groups);$options=$groups->flatMap(fn($g)=>$g->options)->keyBy('id');$bygroup=$groups->keyBy('id');
 $method=new ReflectionMethod($svc,'expandBundleMember');$method->setAccessible(true);$ids=App\Models\Component::where('manual_id',11)->whereNull('deleted_at')->pluck('id','ipl_num');

 $expectations=load('groups-final.json');$byKey=[];foreach($expectations as $g)$byKey[$g['key']]=$g;
 $expectedExpand=function($key)use(&$expectedExpand,$byKey,$ids){$g=$byKey[$key];if($g['type']==='oversize')return [$g['original']=>1,$g['oversize']=>1];$out=[$g['head']=>1];foreach($g['members'] as $m){$family=[$m['ipl']];if($m['expand_ipl_family']){$base=preg_replace('/[A-Z]+$/','',$m['ipl']);$family=$ids->keys()->filter(fn($i)=>preg_replace('/[A-Z]+$/','',$i)===$base)->all();}foreach($family as $i)$out[$i]=max($out[$i]??0,$m['qty']);}foreach($g['nested']??[] as $m)foreach($expectedExpand($m['head']) as $i=>$q)$out[$i]=($out[$i]??0)+$q*$m['qty'];return $out;};
 foreach($groups->where('type','assy') as $g){$o=$g->options->first();$coverage=[];foreach($o->coverages as $member){$args=[&$coverage,$member,1,'prl','test',$g,$o,$bygroup,$options,[],$families,[],false,[]];$method->invokeArgs($svc,$args);}$coverage=array_filter($coverage,fn($row)=>$row['covered_qty']!==PHP_INT_MAX);$expected=$expectedExpand($o->ipl_num);foreach($expected as $ipl=>$qty)ck(($coverage[$ids[$ipl]]['covered_qty']??0)==$qty,'Coverage '.$o->ipl_num.'/'.$ipl);if(count($coverage)!==count($expected)){$report['coverage_error']=['head'=>$o->ipl_num,'expected'=>$expected,'actual'=>array_combine(array_map(fn($id)=>$ids->search($id),array_keys($coverage)),array_column($coverage,'covered_qty'))];}ck(count($coverage)===count($expected),'Unexpected coverage '.$o->ipl_num);}
 $report['assy_runtime_coverage']='PASS';

 file_put_contents(__DIR__.'/post-import-snapshot.json',json_encode(array_combine($tables,array_map(fn($t)=>$db->query('SELECT * FROM `'.$t.'` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),$tables)),JSON_PRETTY_PRINT));
 $gatePos=strpos($sql,'-- FINAL CHECKS AND STRUCTURAL GATE');ck($gatePos!==false,'Gate position');
 $component=(int)$db->query("SELECT id FROM components WHERE manual_id=11 AND ipl_num='4-480'")->fetchColumn();
 $free=(int)$db->query("SELECT id FROM components WHERE manual_id=11 AND ipl_num='2-10'")->fetchColumn();
 $make=function($code,$scope,$type='alternative_pn',$cid=null)use($component){$component=$cid??$component;return "INSERT INTO manual_part_groups(manual_id,code,name,type,behavior,applies_to) VALUES(11,'$code','$code','$type','choose_one','$scope'); INSERT INTO manual_part_group_options(manual_part_group_id,component_id,part_number,ipl_num,label,option_kind,is_default,sort_order) VALUES(LAST_INSERT_ID(),$component,'TEST','4-480','TEST','alternate',1,0);\n";};
 $cases=['existing_new'=>$make('TEST-OVERLAP','["ndt"]'),'new_new'=>$make('TEST-A','["ndt"]','alternative_pn',$free).$make('TEST-B','["ndt"]','alternative_pn',$free),'scope_expansion'=>$make('TEST-EXP','["bushing"]')."UPDATE manual_part_groups SET applies_to='[\"prl\"]' WHERE code='TEST-EXP';\n",'bushing_only'=>$make('TEST-O1','["ndt"]','oversize',$free).$make('TEST-O2','["cad"]','oversize',$free)];
 foreach($cases as $name=>$inject){$before=digest($db,$tables);$bad=substr($sql,0,$gatePos).$inject.substr($sql,$gatePos);ck(strpos(result(raw($db,$bad)),'ROLLED BACK')===0,'Reject '.$name);ck($before===digest($db,$tables),'Atomic rollback '.$name);$report['negative'][$name]='PASS';}
 $before=digest($db,$tables);$db->exec("UPDATE components SET part_number='CONFLICT' WHERE id=4024");$changed=digest($db,$tables);ck(strpos(result(raw($db,$sql)),'ROLLED BACK')===0,'Reject changed PN');ck($changed===digest($db,$tables),'Conflict rollback');$db->exec("UPDATE components SET part_number='MS20426AD3-4' WHERE id=4024");ck($before===digest($db,$tables),'Restore fixture');$report['negative']['changed_part']='PASS';
 // Exercise standalone gate with disjoint form scopes, deleted membership and ASSY reuse.
 $gateChecks=load('structural-checks.json');$db->beginTransaction();
 raw($db,$make('TEST-D1','["ndt"]','alternative_pn',$free).$make('TEST-D2','["cad"]','alternative_pn',$free).$make('TEST-DELETED','["ndt"]'));
 $db->exec("UPDATE manual_part_groups SET deleted_at=NOW() WHERE code='TEST-DELETED'");
 raw($db,$make('TEST-DELETED-OPTION','[\"ndt\"]'));
 $db->exec("UPDATE manual_part_group_options o JOIN manual_part_groups g ON g.id=o.manual_part_group_id SET o.deleted_at=NOW() WHERE g.code='TEST-DELETED-OPTION'");
 $db->exec("INSERT INTO manual_part_group_coverages(manual_part_group_option_id,component_id,qty,applies_to,expand_ipl_family) VALUES((SELECT MIN(o.id) FROM manual_part_group_options o JOIN manual_part_groups g ON g.id=o.manual_part_group_id WHERE g.type='assy'),$component,1,'[\"prl\"]',0)");
 foreach($gateChecks as $name=>$query)ck((bool)$db->query($query)->fetchColumn(),'Legitimate '.$name);
 $db->rollBack();$report['legitimate_disjoint_and_deleted']='PASS';
 $report['result']='PASS';
}catch(Throwable $e){$report['error']=$e->getMessage();}
finally{if($db->inTransaction())$db->rollBack();$pdo->exec('DROP DATABASE `'.$scratch.'`');file_put_contents(__DIR__.'/sql-test.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE);}
exit($report['result']==='PASS'?0:1);

