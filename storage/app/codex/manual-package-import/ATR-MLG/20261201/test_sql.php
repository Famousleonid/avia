<?php
declare(strict_types=1);
require dirname(__DIR__,6).'/vendor/autoload.php';
$app=require dirname(__DIR__,6).'/bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.connections.mysql.host'=>'127.0.0.1','database.connections.mysql.port'=>33318,'database.connections.mysql.database'=>'mysql','database.connections.mysql.username'=>'root','database.connections.mysql.password'=>'']);Illuminate\Support\Facades\DB::purge('mysql');
$cfg=config('database.connections.mysql');if(!in_array($cfg['host'],['localhost','127.0.0.1','::1'],true))throw new RuntimeException('Local only');
$pdo=Illuminate\Support\Facades\DB::connection('mysql')->getPdo();$original=$pdo->query('SELECT DATABASE()')->fetchColumn();
$scratch='avia_atr_review_'.bin2hex(random_bytes(4));$pdo->exec('CREATE DATABASE `'.$scratch.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db=new PDO('mysql:host='.$cfg['host'].';port='.($cfg['port']??3306).';dbname='.$scratch.';charset=utf8mb4',$cfg['username'],$cfg['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>true,PDO::MYSQL_ATTR_MULTI_STATEMENTS=>true]);
function raw($db,$sql){$s=$db->query($sql);$rows=[];do{if($s->columnCount())$rows=array_merge($rows,$s->fetchAll(PDO::FETCH_ASSOC));}while($s->nextRowset());return $rows;}
function result($rows){foreach($rows as $r)if(isset($r['final_status']))return $r['final_status'];return 'NONE';}
function ck($b,$m){if(!$b)throw new RuntimeException($m);}
function digest($db,$tables){$a=[];foreach($tables as $t)$a[$t]=$db->query('SELECT * FROM `'.$t.'` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);return hash('sha256',json_encode($a));}
function load($f){return json_decode(file_get_contents(__DIR__.'/'.$f),true,512,JSON_THROW_ON_ERROR);}
function insert($db,$table,$row){unset($row['active_ipl_num']);$cols=array_keys($row);$db->prepare('INSERT INTO `'.$table.'` (`'.implode('`,`',$cols).'`) VALUES ('.implode(',',array_fill(0,count($cols),'?')).')')->execute(array_values($row));}
$report=['result'=>'FAIL','production_modified'=>false,'working_database_modified'=>false];
try{
 $sn=[];foreach(range(14,19) as $m)$sn[$m]=load('production-'.$m.'.json');
 $schemas=$sn[14]['schema'];$schemas['units']=load('units-schema.json');
 foreach($schemas as $t=>$schema){$ddl=preg_replace('/^  CONSTRAINT[^\n]+\n?/m','',$schema[0]['Create Table']);$ddl=preg_replace('/,\n\)/',"\n)",$ddl);$db->exec($ddl);}
 foreach(load('production-snapshot.json')['manuals'] as $m)if(in_array($m['id'],range(14,19)))insert($db,'manuals',$m);
 $seen=[];foreach($sn as $s){foreach($s['data'] as $t=>$rows)foreach($rows as $row){if(isset($seen[$t][$row['id']]))continue;insert($db,$t,$row);$seen[$t][$row['id']]=1;}foreach($s['units'] as $u)insert($db,'units',$u);}
 $db->exec("INSERT INTO manuals(id,number,title) VALUES(9999,'UNRELATED','Preserve')");$db->exec("INSERT INTO components(manual_id,part_number,name,ipl_num,kit) VALUES(9999,'UNRELATED','Preserve','1-1',1)");
 $tables=array_keys($schemas);$sql=file_get_contents(__DIR__.'/ATR-MLG_20261201_v01_import.sql');$verify=file_get_contents(__DIR__.'/ATR-MLG_20261201_v01_verify.sql');
 $first=result(raw($db,$sql));
 if($first!=='SUCCESS - ATR MLG PACKAGE'){
  $debug='';foreach(explode("\n",$sql) as $n=>$line){$debug.=$line."\n";if(str_starts_with($line,'SET @atr_ok=COALESCE'))$debug.="SELECT ".($n+1)." debug_line,@atr_ok ok;\n";}
  foreach(raw($db,$debug) as $r)if(isset($r['debug_line'])&&!(int)$r['ok']){$report['first_failed_guard_line']=$r['debug_line'];$report['guard_sql']=explode("\n",$sql)[$r['debug_line']-1];break;}
 }
 ck($first==='SUCCESS - ATR MLG PACKAGE','Initial raw import');
 $audit=raw($db,$verify);foreach($audit as $r)ck($r['result']==='PASS','Audit '.json_encode($r));
 $after=digest($db,$tables);ck(result(raw($db,$sql))==='SUCCESS - ATR MLG PACKAGE'&&$after===digest($db,$tables),'Repeat differs');
 $report['positive']=['raw_import'=>true,'select_checks'=>count($audit),'repeat_identical'=>true];
 // Real application services, connected only to this disposable database.
 $conn=Illuminate\Support\Facades\DB::connection('mysql');$conn->getPdo()->exec('USE `'.$scratch.'`');$conn->setDatabaseName($scratch);
 $groups=App\Models\ManualPartGroup::whereIn('manual_id',range(14,19))->with('options.coverages')->get();
 foreach($groups as $group)ck($group->type==='assy'||$group->options->count()>=2,'Editable choice requires two options '.$group->code);
 $svc=app(App\Services\PartGroupCoverageResolver::class);$family=$svc->bundleIplFamiliesForManuals(range(14,19),$groups);$options=$groups->flatMap(fn($g)=>$g->options)->keyBy('id');$bygroup=$groups->keyBy('id');
 $method=new ReflectionMethod($svc,'expandBundleMember');$method->setAccessible(true);
 foreach(load('groups-plan.json')['coverage_expected'] as $code=>$expected){
  $g=$groups->firstWhere('code',$code);$o=$g->options->first();$coverage=[];
  foreach($o->coverages as $member){$args=[&$coverage,$member,1,'prl','test',$g,$o,$bygroup,$options,[],$family,[],false,[]];$method->invokeArgs($svc,$args);}
  $ids=App\Models\Component::where('manual_id',$g->manual_id)->pluck('id','ipl_num');
  ck(count($coverage)===count($expected),'Extra/missing coverage '.$code.' expected '.json_encode($expected).' actual '.json_encode(array_keys($coverage)));
  foreach($expected as $ipl=>$qty)ck(($coverage[$ids[$ipl]]['covered_qty']??0)===$qty,'Coverage qty '.$code.'/'.$ipl);
 }
 $report['runtime_assy']=count(load('groups-plan.json')['coverage_expected']);
 foreach(range(14,19) as $m){
  $manual=App\Models\Manual::findOrFail($m);
  foreach(['ndt','cad','paint'] as $type){
   $before=$db->query("SELECT * FROM std_processes WHERE manual_id=$m AND std='$type' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
   App\Models\StdProcess::syncFromComponentFlagsForManualStd($manual,$type);
   $now=$db->query("SELECT * FROM std_processes WHERE manual_id=$m AND std='$type' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
   ck($before==$now,'STD sync changes '.$m.'/'.$type);
  }
 }
 $map=['32-18-33'=>14,'32-18-34'=>15,'32-18-35'=>16,'32-18-36'=>17,'32-18-59'=>18,'32-38-14'=>19];
 foreach(load('std-plan.json')['rows'] as $r)ck(App\Models\StdProcess::normalizeCsvProcessForManual($map[$r['cmm']],$r['std'],$r['process'],1)===$r['process'],'STD picklist '.$r['cmm'].'/'.$r['ipl']);
 $report['runtime_std']='PASS';
 foreach(load('log-card-orders.json') as $m=>$order){$manual=App\Models\Manual::findOrFail($m);$actual=app(App\Services\ManualLogCardOrder::class)->groups($manual);$expectedFamilies=array_values(array_unique(array_map(fn($i)=>preg_replace('/[A-Z]+$/','',$i),$order)));$actualFamilies=$actual->map(fn($g)=>preg_replace('/[A-Z]+$/','',$g['parts'][0]['ipl']))->all();ck($actualFamilies===$expectedFamilies,'Log Card family order '.$m);}
 $report['runtime_log_card']='PASS';
 foreach(['wrong_manual'=>["UPDATE manuals SET number='WRONG' WHERE id=15","UPDATE manuals SET number='32-18-34' WHERE id=15"],'wrong_part'=>["UPDATE components SET part_number='WRONG' WHERE id=16520","UPDATE components SET part_number='D60975' WHERE id=16520"],'wrong_qty'=>['UPDATE manual_part_group_coverages SET qty=qty+1 ORDER BY id LIMIT 1','UPDATE manual_part_group_coverages SET qty=qty-1 ORDER BY id LIMIT 1']] as $case=>$pair){$db->exec($pair[0]);$before=digest($db,$tables);ck(result(raw($db,$sql))==='ROLLED BACK - NOT IMPORTED'&&$before===digest($db,$tables),'Rollback '.$case);$db->exec($pair[1]);$report['negative'][$case]='PASS';}
 ck($db->query('SELECT kit FROM components WHERE manual_id=9999')->fetchColumn()==1,'Unrelated');
 $report['result']='PASS';$report['sql_sha256']=hash('sha256',$sql);
}catch(Throwable $e){$report['error']=$e->getMessage();throw $e;}
finally{try{if($db->inTransaction())$db->rollBack();}catch(Throwable $ignored){}$db=null;$pdo->exec('USE `'.$original.'`');$pdo->exec('DROP DATABASE `'.$scratch.'`');$report['scratch_removed']=true;file_put_contents(__DIR__.'/sql-test.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES).PHP_EOL;}

