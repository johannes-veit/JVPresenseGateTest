<?php
declare(strict_types=1);
date_default_timezone_set('Europe/Berlin');
require_once dirname(__DIR__).'/libs/JVJohannesGpsDepartureV2.php';
require_once dirname(__DIR__).'/libs/JVResidentDecisionV2.php';
require_once dirname(__DIR__).'/libs/JVResidentVisuState.php';
function jgAssert(bool $v,string $why):void {if(!$v)throw new RuntimeException('JG '.$why);}
function jgRow(int $t,float $m,float $acc=25.0,?float $speed=0.0,int $delay=1):string{
    // Arbitrary synthetic reference; no installation GPS data in tests.
    return date('d.m.Y H:i:s',$t).' | '.date('H:i:s',$t-$delay)
        .' | '.sprintf('%.7f',10.0+$m/111194.9).' | 20.0000000 | '
        .sprintf('%.1f',$acc).' | '.($speed===null?'-':sprintf('%.1f',$speed)).' | -';
}
function jgLog(array $rows):string{
    return "SCHIEBETOR GPS - FAHRPROTOKOLL\nEmpfangszeit | GPS-Zeit | Breitengrad | Laengengrad | Genauigkeit(m) | Tempo(km/h) | Kurs(Grad)\n".implode("\n",$rows);
}
function jgStatus(int $t,float $dist=30,float $acc=25):string{
    return 'SCHIEBETOR v1.6.2-SHADOW – AUTOMATISCH / NUR SHADOW'."\n"
        .'Letzter GPS-OnChange-Check (bleibt nach Timer erhalten): '.date('d.m.Y H:i:s',$t)
        .' | Grund: KEINE_DEUTLICHE_ANNAEHERUNG | Abstand: '.$dist.' m | Fortschritt: 8 m | Genauigkeit: '.$acc.' m | Fixes: 2/2';
}
function jgEval(array $rows,string $status,array $old,int $now,?int $pos=null,?int $in=null):array{
    return JVJohannesGpsDepartureV2::evaluate(jgLog($rows),$status,$old,$now,$pos,$in);
}
$T=1797606000;
$anchorAt=$T-3600;
$anchor=[jgRow($anchorAt-24,8),jgRow($anchorAt-16,3),jgRow($anchorAt-8,5),jgRow($anchorAt,0)];
$status=jgStatus($anchorAt);
$a=jgEval($anchor,$status,[],$T);
jgAssert($a['report']['referenceQualified']===true&&$a['receipt']===[],'historical matched stationary reference only, no historical OUT');
jgAssert(!str_contains(json_encode($a['report']),'10.000')&&!str_contains(json_encode($a['report']),'20.000'),'coordinates not present in report');
$start=$a['next'];
$rows=array_merge($anchor,[jgRow($T-16,190,45.7,null),jgRow($T-8,310,17.8,null),jgRow($T,410,54.7,null)]);
$a=jgEval($rows,$status,$start,$T,$T-60);
jgAssert($a['report']['status']==='OUT_QUALIFIED'&&$a['receipt']['at']===$T,'three live radial uncertainty-checked fixes confirm departure');
$out=$a['next'];$receipt=$a['receipt'];
$a=jgEval($rows,$status,$out,$T+7*3600);
jgAssert($a['receipt']['at']===$T&&$a['report']['status']==='OUT_QUALIFIED','confirmed OUT survives stale GPS without inventing new receipt');
$a=jgEval($rows,$status,[],$T+7*3600);
jgAssert($a['receipt']===[],'no historic raw log bootstrap of OUT on new installation');
$a=jgEval($rows,jgStatus($anchorAt,120),[],$T);
jgAssert(!$a['report']['referenceQualified']&&$a['receipt']===[],'unqualified gate reference never yields OUT');
$a=jgEval($rows,jgStatus($anchorAt,30,40),[],$T);
jgAssert(!$a['report']['referenceQualified'],'reported accuracy must match raw anchor row');
// Direction, live delay, quality, and point order guards.
foreach([
    [jgRow($T-16,410,20),jgRow($T-8,310,20),jgRow($T,190,20)],
    [jgRow($T-16,190,45),jgRow($T-8,310,90),jgRow($T,410,30)],
    [jgRow($T-16,190,20,20,50),jgRow($T-8,310,20,20,50),jgRow($T,410,20,20,50)],
    [jgRow($T-16,190,20),jgRow($T-8,310,20),jgRow($T,2100,20)],
    [jgRow($T-16,410,20),jgRow($T-8,430,20),jgRow($T,440,20)]
] as $set){
    $x=jgEval(array_merge($anchor,$set),$status,$start,$T);
    jgAssert($x['receipt']===[],'bad direction / accuracy / delay / jump / moving already far not accepted');
}
// Brief near-house road pass at road speed cannot reclassify the person.
$pass=array_merge($rows,[jgRow($T+600,190,25,40),jgRow($T+608,30,25,35),jgRow($T+616,170,25,40)]);
$a=jgEval($pass,$status,$out,$T+616);
jgAssert($a['receipt']['at']===$T&&$a['report']['nearSince']===null,'drive-by with motion does not erase OUT');
$near=array_merge($pass,[jgRow($T+1000,10,25,1),jgRow($T+1008,5,25,0),jgRow($T+1016,0,25,0)]);
$a=jgEval($near,$status,$a['next'],$T+1016);
jgAssert($a['report']['status']==='OUT_NEAR_RETURN_PENDING','stationary near reference is possible return, not HOME');
$pending=$a['next'];
$a=jgEval($near,$status,$pending,$T+1016+301);
jgAssert($a['receipt']['inside']===true&&$a['receipt']['basis']==='LOCAL_JOHANNES_GPS_RETURN_UNCONFIRMED','prolonged stationary near returns UNKNOWN evidence');
$a=jgEval($near,$status,$pending,$T+1017,$T+1017);
jgAssert($a['receipt']['inside']===true&&$a['receipt']['at']===$T+1017,'positive newer home MAC supersedes old OUT immediately');
$a=jgEval($rows,$status,$out,$T+100,null,$T+100);
jgAssert($a['receipt']['inside']===true,'real new EGI IN supersedes GPS OUT');
// V2 uses independently bound home WLAN, not a vehicle or camera assumption.
$oldEgi=JVResidentDecisionV2::zoneReceipt(['verified'=>true,'key'=>'EGI:35965:50000:41869:28055',
    'inside'=>true,'changedAt'=>$T-900,'updatedAt'=>$T-900],$T);
$zone=JVResidentDecisionV2::johannesZoneWithGps($oldEgi,$receipt,$T+400);
jgAssert($zone['basis']==='LOCAL_JOHANNES_GPS_OUT','new GPS OUT beats stale EGI IN');
jgAssert(JVResidentDecisionV2::johannesZoneWithGps([],$receipt,$T+400)===$receipt,'GPS remains independent if EGI unavailable');
$w=['schema'=>1,'authority'=>'EXISTING_WLAN_MAC_HINTS_READ_ONLY','enabled'=>true,'people'=>[
    'johannes'=>['validatedExistingVariablePair'=>true,'sourceKey'=>'WLAN:19980:26497',
        'wlanBoolean'=>false,'lastMacContactAt'=>$T-60,'recentMacEvidence'=>false]]];
$s=['schema'=>1,'authority'=>'PHONE_CURRENT_SSID_READ_ONLY_WORK_CONTEXT','enabled'=>true,'people'=>[]];
$v=JVResidentVisuState::evaluate($w,$s,[],[],[],[],[],$T+400);
$r=JVResidentDecisionV2::evaluate($v['report'],$w,$s,['johannes'=>$zone],[],$T+400);
jgAssert($r['report']['people']['johannes']['status']==='AWAY'
    &&$r['report']['people']['carina']['status']==='UNKNOWN','GPS OUT plus lost WLAN proves only the personal handset absence indication');
jgAssert($r['report']['mayArmAlarm']===false&&$r['report']['mayChangeOtherModules']===false,'no control authority');
$r2=JVResidentDecisionV2::evaluate($v['report'],[],$s,['johannes'=>$zone],[],$T+400);
jgAssert($r2['report']['people']['johannes']['status']==='UNKNOWN','GPS alone not sufficient');
echo "JOHANNES GPS local reference, no replay, trip departure, drive-through, return and V2 integration PASS\n";
