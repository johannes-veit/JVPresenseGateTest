<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/libs/JVCompanyWiFiEvidence.php';
require_once dirname(__DIR__).'/libs/JVResidentDecisionV2.php';
require_once dirname(__DIR__).'/libs/JVResidentVisuState.php';
require_once dirname(__DIR__).'/libs/JVResidentTileDashboard.php';
function iwAssert(bool $ok,string $why):void{if(!$ok)throw new RuntimeException('IOS_WORK: '.$why);}
function iwRun(int $now,string $ssid,int $ssidAt,int $macAt,bool $macOn,array $geo,array $old=[],array $visuOld=[],int $ssidId=42876,bool $verified=true):array {
    $work=JVCompanyWiFiEvidence::evaluate([
        'carina'=>['verified'=>$verified,'ssid'=>$ssid,'updatedAt'=>$ssidAt,'sourceVariableID'=>$ssidId],
        'johannes'=>['verified'=>true,'ssid'=>'Intern-Veit','updatedAt'=>$ssidAt,'sourceVariableID'=>21780]
    ],$now,true);
    $w=['schema'=>1,'authority'=>'EXISTING_WLAN_MAC_HINTS_READ_ONLY','enabled'=>true,'people'=>[
        'carina'=>['validatedExistingVariablePair'=>true,'sourceKey'=>'WLAN:38430:10760',
            'wlanBoolean'=>$macOn,'lastMacContactAt'=>$macAt,'recentMacEvidence'=>$macOn&&$now-$macAt<=660,
            'state'=>$macOn&&$now-$macAt<=660?'MAC_CONFIRMED_RECENT_DEVICE_HINT':'NO_RECENT_MAC_CONFIRMATION_NOT_ABSENCE']
    ]];
    $v=JVResidentVisuState::evaluate($w,$work,[],[],[],[],$visuOld,$now);
    $r=JVResidentDecisionV2::evaluate($v['report'],$w,$work,['carina'=>$geo],$old,$now);
    return [$r['report'],$r['next'],$v['next'],$work];
}
function iwGeo(int $at,bool $inside,int $now):array{
    return JVResidentDecisionV2::zoneReceipt(['verified'=>true,'key'=>'GEOFENCY:48903:45439:39169:45666',
        'inside'=>$inside,'changedAt'=>$at,'updatedAt'=>$at],$now);
}
$T=1797912000;
foreach(['Intern-Veit','Privat-Veit'] as $name){
    $g=iwGeo($T-600,true,$T);
    [$r,$state,$v]=iwRun($T,$name,$T-5,$T-600,false,$g);
    iwAssert($r['people']['carina']['status']==='WORK','fresh exact firm SSID');
    foreach([301,901,4*3600,8*3600,23*3600] as $elapsed){
        $n=$T+$elapsed;
        [$r,$state,$v,$work]=iwRun($n,$name,$T-5,$T-600,false,$g,$state,$v);
        iwAssert($r['people']['carina']['status']==='WORK'
            &&$r['people']['carina']['reason']==='CARINA_WORK_WIFI_EVENT','entire shift stays WORK without iOS heartbeat');
        iwAssert($r['people']['johannes']['status']==='UNKNOWN','Android heartbeat still expires');
        $tile=JVResidentTileDashboard::compactState(['schema'=>1,'authority'=>'CURRENT_STATUS_ONLY_SAFE_HTML_TILE',
            'residentDecisionV2'=>$r],$n);
        iwAssert($tile['people']['carina']['status']==='In Firma'
            &&$tile['people']['carina']['eventOnlyLastWifiNotCurrentProof']===true
            &&JVResidentDecisionV2::displayString($tile['people']['carina'])==='FIRMA (letzte iPhone-WLAN-Meldung)',
            'all display paths use explicitly labelled work event');
        iwAssert($tile['mayArmAlarm']===false&&$work['mayArmAlarm']===false
            &&($elapsed>900?($work['people']['carina']['workRecent']===false):true),
            'held event is not promoted to live occupancy/automation evidence');
    }
    [$r]=iwRun($T+86410,$name,$T-5,$T-600,false,$g,$state,$v);
    iwAssert($r['people']['carina']['status']==='UNKNOWN','bounded 24h event, not indefinite false certainty');
}
// After an observed departure, old firm event cannot reappear on return IN.
$F=$T+3600;$in=iwGeo($T-800,true,$T);
[$r,$state,$v]=iwRun($F,'Intern-Veit',$T,$T-600,false,$in);
iwAssert($r['people']['carina']['status']==='WORK','already stale work event accepted after update');
$out=iwGeo($F+30,false,$F+300);
[$r,$state,$v]=iwRun($F+300,'Intern-Veit',$T,$T-600,false,$out,$state,$v);
iwAssert($r['people']['carina']['status']==='AWAY','new OUT with verified WLAN absent defeats work event');
$return=iwGeo($F+400,true,$F+500);
[$r,$state,$v]=iwRun($F+500,'Intern-Veit',$T,$T-600,false,$return,$state,$v);
iwAssert($r['people']['carina']['status']==='UNKNOWN','old firm event cannot reappear after later broad-zone IN');
[$r]=iwRun($F+900,'Privat-Veit',$F+600,$T-600,false,$return,$state,$v);
iwAssert($r['people']['carina']['status']==='WORK','new personal firm event starts next work period');
// A later HOME observation, even after it ages, defeats old WORK.
[$r,$s,$v]=iwRun($F,'Intern-Veit',$T,$T-600,false,$in);
[$r,$s,$v]=iwRun($F+3,'Intern-Veit',$T,$F+2,true,$in,$s,$v);
iwAssert($r['people']['carina']['status']==='HOME','new verified home MAC overrides held work');
[$r,$s,$v]=iwRun($F+1000,'Intern-Veit',$T,$F+2,false,$in,$s,$v);
iwAssert($r['people']['carina']['status']==='UNKNOWN','work remains blocked after HOME signal ages');
// Explicit disconnected or other/EXT SSID revokes old firm message.
foreach(['','Privat-Veit-EXT','Veit-FilzenerWeg','OTHER'] as $contradiction){
    [$r,$s,$v]=iwRun($F,'Intern-Veit',$T,$T-600,false,$in);
    [$r,$s,$v]=iwRun($F+1000,$contradiction,$F+1,$T-600,false,$in,$s,$v);
    iwAssert($r['people']['carina']['status']==='UNKNOWN','other/empty/old HOME SSID not held as work');
    [$r]=iwRun($F+1100,'Intern-Veit',$T,$T-600,false,$in,$s,$v);
    iwAssert($r['people']['carina']['status']==='UNKNOWN','replayed firm event invalidated');
}
[$r,$s,$v]=iwRun($F,'Intern-Veit',$T,$T-600,false,$in);
[$r]=iwRun($F+100,'Intern-Veit',$T,$T-600,false,$in,$s,$v,42876,false);
iwAssert($r['people']['carina']['status']==='UNKNOWN','source not verified never holds work');
[$r]=iwRun($F+100,'Intern-Veit',$T,$T-600,false,$in,$s,$v,21780);
iwAssert($r['people']['carina']['status']==='UNKNOWN','shared SSID source not trusted');
[$r]=iwRun($F+100,'Intern-Veit',$T,$T-600,false,$in,$s,$v,99999);
iwAssert($r['people']['carina']['status']==='UNKNOWN','rebound source old event not trusted');
[$r]=iwRun($F,'Veit-FilzenerWeg',$T,$T-600,false,$in);
iwAssert($r['people']['carina']['status']==='UNKNOWN','18 Dec stale HOME regression not reintroduced');
echo "CARINA iOS firm SSID event-only shift, OUT/HOME/replay guards and canonical display PASS\n";
