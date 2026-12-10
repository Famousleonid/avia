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
 $s=load('production-39.json');$schemas=$s['schema'];$schemas['units']=load('units-schema.json');
 foreach($schemas as $t=>$schema){$ddl=preg_replace('/^  CONSTRAINT[^\n]+\n?/m','',$schema[0]['Create Table']);$ddl=preg_replace('/,\n\)/',"\n)",$ddl);$db->exec($ddl);}
 insert($db,'manuals',load('production-discovery.json')['manuals'][0]);
 foreach($s['data'] as $t=>$rows)foreach($rows as $row)insert($db,$t,$row);
 foreach($s['units'] as $u)insert($db,'units',$u);
 $db->exec("INSERT INTO manuals(id,number,title) VALUES(9999,'UNRELATED','Preserve')");$db->exec("INSERT INTO components(manual_id,part_number,name,ipl_num,kit) VALUES(9999,'UNRELATED','Preserve','1-1',1)");
 $tables=array_keys($schemas);$sql=file_get_contents(__DIR__.'/32-20-01_20261202_v01_import.sql');$verify=file_get_contents(__DIR__.'/32-20-01_20261202_v01_verify.sql');
 $first=result(raw($db,$sql));
 if($first!=='SUCCESS - 32-20-01 PACKAGE'){
  $debug='';foreach(explode("\n",$sql) as $n=>$line){$debug.=$line."\n";if(str_starts_with($line,'SET @m39_ok=COALESCE'))$debug.="SELECT ".($n+1)." debug_line,@m39_ok ok;\n";}
  foreach(raw($db,$debug) as $r)if(isset($r['debug_line'])&&!(int)$r['ok']){$report['first_failed_guard_line']=$r['debug_line'];$report['guard_sql']=explode("\n",$sql)[$r['debug_line']-1];break;}
 }
 ck($first==='SUCCESS - 32-20-01 PACKAGE','Initial raw import');
 $audit=raw($db,$verify);foreach($audit as $r)ck($r['result']==='PASS','Audit '.json_encode($r));
 $after=digest($db,$tables);ck(result(raw($db,$sql))==='SUCCESS - 32-20-01 PACKAGE'&&$after===digest($db,$tables),'Repeat differs');
 $report['positive']=['raw_import'=>true,'select_checks'=>count($audit),'repeat_identical'=>true];

 // Real services use only the disposable database.
 $conn=Illuminate\Support\Facades\DB::connection('mysql');$conn->getPdo()->exec('USE `'.$scratch.'`');$conn->setDatabaseName($scratch);
 $groups=App\Models\ManualPartGroup::where('manual_id',39)->with('options.coverages')->get();
 foreach($groups as $g)ck($g->type==='assy'||$g->options->count()>=2,'Choice needs two options '.$g->code);
 foreach(['prl','ndt','cad','stress','paint','bushing'] as $scope)app(App\Services\PartVariantGrouping::class)->explicitKeys([39],$scope);
 $svc=app(App\Services\PartGroupCoverageResolver::class);$families=$svc->bundleIplFamiliesForManuals([39],$groups);$options=$groups->flatMap(fn($g)=>$g->options)->keyBy('id');$bygroup=$groups->keyBy('id');
 $method=new ReflectionMethod($svc,'expandBundleMember');$method->setAccessible(true);$ids=App\Models\Component::where('manual_id',39)->whereNull('deleted_at')->pluck('id','ipl_num');$coverageByHead=[];
 foreach($groups->where('type','assy') as $g){$o=$g->options->first();$coverage=[];foreach($o->coverages as $member){$args=[&$coverage,$member,1,'prl','test',$g,$o,$bygroup,$options,[],$families,[],false,[]];$method->invokeArgs($svc,$args);}ck(($coverage[$o->component_id]['covered_qty']??0)===1,'ASSY head '.$g->code);foreach($coverage as $id=>$row)ck($ids->contains($id)&&$row['covered_qty']>0,'Invalid coverage '.$g->code);$coverageByHead[$o->ipl_num]=$coverage;}
 $limits=[
  '2-160'=>[['2-170'=>2,'2-175'=>2,'2-180'=>2,'2-185'=>2,'2-190'=>1],['2-170A','2-170B','2-180-REPAIR']],
  '2-160A'=>[['2-170A'=>2,'2-170B'=>2,'2-180'=>2],['2-170','2-180-REPAIR']],
  '3-100'=>[['3-105'=>4,'3-105B'=>4,'3-110'=>1],['3-105A','3-110A']],
  '3-100A'=>[['3-105A'=>4,'3-110A'=>1],['3-105','3-105B','3-110']],
  '4-145'=>[['4-170'=>1,'4-175'=>1],['4-170A','4-175A','4-176','4-180']],
  '4-145A'=>[['4-170A'=>2,'4-175A'=>1,'4-180'=>1,'4-180A'=>1],['4-170','4-175','4-176A']],
  '4-146A'=>[['4-170A'=>2,'4-176A'=>1],['4-175A','4-176']],
  '4-280'=>[['4-300'=>2,'4-300A'=>2,'4-340'=>1,'4-320'=>4],['4-340A']],
  '4-280C'=>[['4-300'=>2,'4-300A'=>2,'4-340A'=>1],['4-340']],
  '5-165'=>[['5-172'=>1,'5-175'=>1],['5-172A','5-175A']],
  '5-165A'=>[['5-172A'=>1,'5-175A'=>1],['5-172','5-175']],
  '5-200'=>[['5-205'=>2,'5-207'=>4,'5-210'=>1],['5-210A','5-208','5-208A']],
  '5-200A'=>[['5-205'=>2,'5-207'=>4,'5-210A'=>1,'5-208'=>1,'5-208A'=>1],['5-210']],
  '5-227'=>[['5-230'=>2,'5-235'=>1],['5-230A','5-230B','5-235A']],
  '5-258A'=>[['5-260A'=>1,'5-265A'=>1],['5-260','5-265']],
  '5-284'=>[['5-285A'=>2,'5-287A'=>1],['5-285','5-285B','5-285C','5-287']],
  '5-295'=>[['5-300'=>2,'5-305'=>1],[]]
 ];
 foreach($limits as $head=>[$must,$absent]){foreach($must as $i=>$qty)ck(($coverageByHead[$head][$ids[$i]]['covered_qty']??0)===$qty,'Coverage '.$head.'/'.$i);foreach($absent as $i)ck(!isset($coverageByHead[$head][$ids[$i]]),'Forbidden coverage '.$head.'/'.$i);}
 $report['runtime_assy']=count($coverageByHead);$report['configuration_boundaries']=count($limits);$report['overlapping_groups']='none';
 $manual=App\Models\Manual::findOrFail(39);
 foreach(['ndt','cad','paint'] as $type){$before=$db->query("SELECT * FROM std_processes WHERE manual_id=39 AND std='$type' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);App\Models\StdProcess::syncFromComponentFlagsForManualStd($manual,$type);$now=$db->query("SELECT * FROM std_processes WHERE manual_id=39 AND std='$type' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);ck($before==$now,'STD sync '.$type);}
 foreach(load('std-plan.json')['rows'] as $r)ck(App\Models\StdProcess::normalizeCsvProcessForManual(39,$r['std'],$r['process'],1)===$r['process'],'STD picklist '.$r['std'].'/'.$r['ipl']);
 $report['runtime_std']='PASS';
 $actual=app(App\Services\ManualLogCardOrder::class)->groups($manual);$expectedFamilies=array_values(array_unique(array_map(fn($i)=>preg_replace('/[A-Z]+$/','',$i),load('log-card-plan.json')['ordered_ipls'])));$actualFamilies=$actual->map(fn($g)=>preg_replace('/[A-Z]+$/','',$g['parts'][0]['ipl']))->all();ck($actualFamilies===$expectedFamilies,'Log Card family order');$report['runtime_log_card']='PASS';
 $sheet=load('check-sheet-source.json');ck($sheet['header']['library']==='244'&&count($sheet['rows'])===5&&count(array_filter($sheet['rows'],fn($r)=>$r['task']!==''))===3,'Check Sheet');
 foreach(['wrong_manual'=>["UPDATE manuals SET number='WRONG' WHERE id=39","UPDATE manuals SET number='32-20-01' WHERE id=39"],'wrong_part'=>["UPDATE components SET part_number='WRONG' WHERE id=4502","UPDATE components SET part_number='8514-1' WHERE id=4502"],'wrong_qty'=>['UPDATE manual_part_group_coverages SET qty=qty+1 ORDER BY id LIMIT 1','UPDATE manual_part_group_coverages SET qty=qty-1 ORDER BY id LIMIT 1']] as $case=>$pair){$db->exec($pair[0]);$before=digest($db,$tables);ck(result(raw($db,$sql))==='ROLLED BACK - NOT IMPORTED'&&$before===digest($db,$tables),'Rollback '.$case);$db->exec($pair[1]);$report['negative'][$case]='PASS';}
 ck($db->query('SELECT kit FROM components WHERE manual_id=9999')->fetchColumn()==1,'Unrelated');
 // Structural gate stress tests. Extra rows are in this disposable database only.
 $checks=load('expected-checks.json');$struct=$checks['STRUCTURE overlapping effective scopes'];
 $addGroup=function($code,$type,$scopes,$component,$deleted=false)use($db){
  insert($db,'manual_part_groups',['manual_id'=>39,'code'=>$code,'name'=>$code,'type'=>$type,'behavior'=>'choose_one','applies_to'=>json_encode($scopes),'deleted_at'=>$deleted?'2026-01-01 00:00:00':null]);$g=(int)$db->lastInsertId();
  insert($db,'manual_part_group_options',['manual_part_group_id'=>$g,'component_id'=>$component,'part_number'=>'TEST','ipl_num'=>'TEST','option_kind'=>'standard','sort_order'=>0,'is_default'=>1]);return $g;
 };
 $clearGroups=function()use($db){$db->exec("DELETE o FROM manual_part_group_options o JOIN manual_part_groups g ON g.id=o.manual_part_group_id WHERE g.code LIKE 'gate-%'");$db->exec("DELETE FROM manual_part_groups WHERE code LIKE 'gate-%'");};
 // Remove aggregate group totals only in adversarial/positive variants so they cannot mask the gate.
 $gateSql=$sql;foreach(['Group count','Options count','Coverage count'] as $k)$gateSql=str_replace('SET @m39_ok=COALESCE(@m39_ok AND ('.$checks[$k].'),0);','-- Aggregate disabled only in gate test.',$gateSql);
 $g=$addGroup('gate-existing-new','alternative_pn',['prl'],$ids['2-170A']);ck(!(bool)$db->query($struct)->fetchColumn(),'Gate detects existing-new');$before=digest($db,$tables);ck(result(raw($db,$gateSql))==='ROLLED BACK - NOT IMPORTED'&&$before===digest($db,$tables),'Existing-new atomic rollback');$clearGroups();$report['group_gate']['existing_vs_new']='PASS';
 $g1=$addGroup('gate-new-a','alternative_pn',['ndt'],$ids['1-115']);$g2=$addGroup('gate-new-b','alternative_pn',['cad'],$ids['1-115']);ck((bool)$db->query($struct)->fetchColumn(),'Disjoint scopes allowed');
 foreach(['prl','ndt','cad','stress','paint','bushing'] as $scope)app(App\Services\PartVariantGrouping::class)->explicitKeys([39],$scope);
 ck(result(raw($db,$gateSql))==='SUCCESS - 32-20-01 PACKAGE','Legitimate disjoint groups import');
 $before=digest($db,$tables);$expanded=str_replace('SET @m39_ok=1;','SET @m39_ok=1;'."\nUPDATE manual_part_groups SET applies_to='[\"ndt\",\"cad\"]' WHERE id=$g2;",$gateSql);ck(result(raw($db,$expanded))==='ROLLED BACK - NOT IMPORTED'&&$before===digest($db,$tables),'Scope expansion atomic rollback');$clearGroups();$report['group_gate']['disjoint_scopes']='PASS';$report['group_gate']['scope_expansion']='PASS';
 $g1=$addGroup('gate-os-a','oversize',['ndt'],$ids['4-285']);$g2=$addGroup('gate-os-b','oversize',['cad'],$ids['4-285']);ck(!(bool)$db->query($struct)->fetchColumn(),'Bushing-only conflict detected');$before=digest($db,$tables);ck(result(raw($db,$gateSql))==='ROLLED BACK - NOT IMPORTED'&&$before===digest($db,$tables),'Bushing-only atomic rollback');$clearGroups();$report['group_gate']['bushing_only_overlap']='PASS';
 $g=$addGroup('gate-deleted','alternative_pn',[],$ids['2-170A'],true);ck((bool)$db->query($struct)->fetchColumn(),'Deleted group ignored');$db->exec("UPDATE manual_part_groups SET deleted_at=NULL WHERE id=$g");$db->exec("UPDATE manual_part_group_options SET deleted_at=NOW() WHERE manual_part_group_id=$g");ck((bool)$db->query($struct)->fetchColumn(),'Deleted option ignored');ck(result(raw($db,$gateSql))==='SUCCESS - 32-20-01 PACKAGE','Deleted group/option permitted');$clearGroups();$report['group_gate']['deleted_records']='PASS';
 $component=$ids['1-115'];$inject="INSERT INTO manual_part_groups(manual_id,code,name,type,behavior,applies_to) VALUES(39,'gate-new-1','gate-new-1','alternative_pn','choose_one','[\"paint\"]'); SET @gate_g1=LAST_INSERT_ID(); INSERT INTO manual_part_group_options(manual_part_group_id,component_id,part_number,ipl_num,option_kind) VALUES(@gate_g1,$component,'TEST','TEST','standard'); INSERT INTO manual_part_groups(manual_id,code,name,type,behavior,applies_to) VALUES(39,'gate-new-2','gate-new-2','alternative_pn','choose_one','[\"paint\"]'); SET @gate_g2=LAST_INSERT_ID(); INSERT INTO manual_part_group_options(manual_part_group_id,component_id,part_number,ipl_num,option_kind) VALUES(@gate_g2,$component,'TEST','TEST','standard');";
 $before=digest($db,$tables);$newNew=str_replace('SET @m39_ok=1;',"SET @m39_ok=1;\n".$inject,$gateSql);ck(result(raw($db,$newNew))==='ROLLED BACK - NOT IMPORTED'&&$before===digest($db,$tables),'New-new atomic rollback');$report['group_gate']['new_vs_new']='PASS';
 $before=digest($db,$tables);ck(result(raw($db,$sql))==='SUCCESS - 32-20-01 PACKAGE'&&$before===digest($db,$tables),'Final delivered-byte repeat');$report['group_gate']['assy_reuse_and_repeat']='PASS';
 $report['result']='PASS';$report['sql_sha256']=hash('sha256',$sql);
}catch(Throwable $e){$report['error']=$e->getMessage();throw $e;}
finally{try{if($db->inTransaction())$db->rollBack();}catch(Throwable $ignored){}$db=null;$pdo->exec('USE `'.$original.'`');$pdo->exec('DROP DATABASE `'.$scratch.'`');$report['scratch_removed']=true;file_put_contents(__DIR__.'/sql-test.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES).PHP_EOL;}

