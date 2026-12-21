<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/libs/JVResidentDecisionV2.php';
require_once dirname(__DIR__).'/libs/JVResidentVisuState.php';
require_once dirname(__DIR__).'/libs/JVResidentTileDashboard.php';

function v2assert(bool $ok,string $why):void {
    if(!$ok) throw new RuntimeException('RESIDENT_V2: '.$why);
}
$T=1797606000;
function v2Zone(string $person,bool $inside,int $at,int $now,?int $updated=null):array {
    return JVResidentDecisionV2::zoneReceipt([
        'verified'=>true,
        'key'=>$person==='johannes'?'EGI:35965:50000:41869:28055':'GEOFENCY:48903:45439:39169:45666',
        'inside'=>$inside,'changedAt'=>$at,'updatedAt'=>$updated??$at
    ],$now);
}
function v2Mac(string $person,bool $on,int $contact,int $now):array {
    $fresh=$on&&$now-$contact<=660;
    return ['validatedExistingVariablePair'=>true,'sourceKey'=>$person==='johannes'?'WLAN:19980:26497':'WLAN:38430:10760',
        'wlanBoolean'=>$on,'lastMacContactAt'=>$contact,'recentMacEvidence'=>$fresh,
        'state'=>$fresh?'MAC_CONFIRMED_RECENT_DEVICE_HINT':'NO_RECENT_MAC_CONFIRMATION_NOT_ABSENCE'];
}
function v2Ssid(string $person,string $zone,int $at,int $now):array {
    $age=$now-$at;
    return ['sourceVerified'=>true,'sourceKey'=>$person==='johannes'?'SSID:21780':'SSID:42876',
        'sourceUpdatedAt'=>$at,'ageSeconds'=>$age,'homeSsidRecent'=>$zone==='HOME'&&$age<=900,
        'workRecent'=>$zone==='WORK'&&$age<=900,'lastWifiChangeZone'=>$person==='carina'?$zone:null,
        'status'=>$age>900?'STALE_CURRENT_SSID_UNCONFIRMED':($zone==='HOME'?'HOME_SSID_PHONE_HINT':'WORK_FIRMEN_WLAN_PHONE')];
}
function v2Run(array $wm,array $sm,array $geo,array $prior,int $now,array $visuPrior=[]):array {
    $w=['schema'=>1,'authority'=>'EXISTING_WLAN_MAC_HINTS_READ_ONLY','enabled'=>true,'people'=>$wm];
    $s=['schema'=>1,'authority'=>'PHONE_CURRENT_SSID_READ_ONLY_WORK_CONTEXT','enabled'=>true,'people'=>$sm];
    $v=JVResidentVisuState::evaluate($w,$s,[],[],[],[],$visuPrior,$now);
    $res=JVResidentDecisionV2::evaluate($v['report'],$w,$s,$geo,$prior,$now);
    return [$res['report'],$res['next'],$v['next']];
}
function v2Status(array $r,string $p):string {return $r['people'][$p]['status'];}

// Last night: both home. Carina's event-only SSID is not a heartbeat.
$home=['johannes'=>v2Mac('johannes',true,$T-5,$T),'carina'=>v2Mac('carina',true,$T-5,$T)];
$ssid=['carina'=>v2Ssid('carina','HOME',$T-5,$T)];
$zones=['johannes'=>v2Zone('johannes',true,$T-60,$T),'carina'=>v2Zone('carina',true,$T-60,$T)];
[$r,$state,$visu]=v2Run($home,$ssid,$zones,[],$T);
v2assert(v2Status($r,'johannes')==='HOME'&&v2Status($r,'carina')==='HOME','current home MAC works independent of old source');
$now=$T+1200;
$off=['johannes'=>v2Mac('johannes',false,$T-5,$now),'carina'=>v2Mac('carina',false,$T-5,$now)];
$ssid=['carina'=>v2Ssid('carina','HOME',$T-5,$now)];
[$r,$state,$visu]=v2Run($off,$ssid,$zones,$state,$now,$visu);
v2assert(v2Status($r,'carina')==='UNKNOWN'&&v2Status($r,'johannes')==='UNKNOWN',
    'no location invented from old iPhone SSID or WiFi loss alone');

// Carina leaves shared zone; another zone later overwrites global Timestamp.
// The real local HOME flag change time survives. Johannes still has no OUT.
$co=v2Zone('carina',false,$T+90,$now,$T+1000);
v2assert($co['at']===$T+90,'same Boolean rewrite does not freshen last local zone change');
$zones['carina']=$co;
[$r,$state,$visu]=v2Run($off,$ssid,$zones,$state,$now,$visu);
v2assert(v2Status($r,'carina')==='AWAY'&&v2Status($r,'johannes')==='UNKNOWN',
    'independent Carina OUT + WLAN loss despite old SSID; no TV/other-person dependency');
$zones['johannes']=v2Zone('johannes',false,$T+120,$now);
[$r,$state,$visu]=v2Run($off,$ssid,$zones,$state,$now,$visu);
v2assert(v2Status($r,'johannes')==='AWAY'&&v2Status($r,'carina')==='AWAY','both independently away');

// Eight hours later, reload durable state (no new OUT fabricated).
$late=$T+28800;
[$r,$state,$visu]=v2Run($off,$ssid,$zones,json_decode(json_encode($state),true),$late);
v2assert(v2Status($r,'carina')==='AWAY'&&$r['people']['carina']['awayRetained'],'away retained beyond 30 min and six hours');
v2assert(v2Status($r,'johannes')==='AWAY','independent away persisted across restart');
$history=count($state['history']);
[$r,$state,$visu]=v2Run($off,$ssid,$zones,$state,$late+60);
v2assert(count($state['history'])===$history,'repeated idle poll does not invent a status/decision journal entry');
[$untrusted]=v2Run($off,$ssid,$zones,[],$late);
v2assert(v2Status($untrusted,'carina')==='UNKNOWN','old OUT cannot bootstrap new absence without previous accepted evidence');

// Return IN means shared home/work area, not necessarily house.
$return=$zones;$return['carina']=v2Zone('carina',true,$late,$late+60);
[$r,$state,$visu]=v2Run($off,$ssid,$return,$state,$late+60,$visu);
v2assert(v2Status($r,'carina')==='UNKNOWN'&&v2Status($r,'johannes')==='AWAY','IN invalidates away but is not home proof');
$returnWifi=$off;$returnWifi['carina']=v2Mac('carina',true,$late+61,$late+62);
[$r,$state,$visu]=v2Run($returnWifi,$ssid,$return,$state,$late+62,$visu);
v2assert(v2Status($r,'carina')==='HOME'&&v2Status($r,'johannes')==='AWAY','new WiFi confirms individual home');
[$r,$state,$visu]=v2Run($off,$ssid,$zones,$state,$late+1000,$visu);
v2assert(v2Status($r,'carina')==='UNKNOWN','regressed previously superseded OUT cannot resurrect');

// A genuine newer MAC contact supersedes OUT even if Geofence IN is lost.
$N=$T+2000;$geo=['carina'=>v2Zone('carina',false,$T+90,$N)];
[$r,$a,$v]=v2Run($off,$ssid,$geo,[],$N);
v2assert(v2Status($r,'carina')==='AWAY','fresh OUT with MAC loss initially corroborated');
$back=$off;$back['carina']=v2Mac('carina',true,$N+2,$N+3);
[$r,$a,$v]=v2Run($back,$ssid,$geo,$a,$N+3,$v);
v2assert(v2Status($r,'carina')==='HOME','newer MAC wins against missed IN');
$back['carina']=v2Mac('carina',false,$N+2,$N+1000);
[$r,$a,$v]=v2Run($back,$ssid,$geo,$a,$N+1000,$v);
v2assert(v2Status($r,'carina')==='UNKNOWN','superseded OUT never reappears when MAC ages');

// OUT alone is not enough; unverified MAC/read error and recent conflict.
[$r,$a,$v]=v2Run([], $ssid,$geo,[],$N);
v2assert(v2Status($r,'carina')==='UNKNOWN','unverified WLAN cannot certify departure');
$conflictMac=['carina'=>v2Mac('carina',true,$T+50,$T+180)];
[$r]=v2Run($conflictMac,[],$geo,[],$T+180);
v2assert(v2Status($r,'carina')==='UNKNOWN','recent pre-OUT WiFi conflicts, never false green or away');
$equal=['carina'=>v2Mac('carina',true,$T+90,$T+180)];
[$r]=v2Run($equal,[],$geo,[],$T+180);
v2assert(v2Status($r,'carina')==='UNKNOWN','same-time contradictory signal not newer return');
$newer=['carina'=>v2Mac('carina',true,$T+100,$T+180)];
[$r]=v2Run($newer,[],$geo,[],$T+180);
v2assert(v2Status($r,'carina')==='HOME','verified newer home network supersedes OUT');
[$r]=v2Run($off,['carina'=>v2Ssid('carina','WORK',$N-1,$N)],$geo,[],$N);
v2assert(v2Status($r,'carina')==='WORK','company SSID still works despite prior OUT');

// Source loss / rebinding and clock rollback cannot replay a stale OUT.
[$r,$a]=v2Run($off,$ssid,$geo,[],$N);
[$r,$b]=v2Run([],[],$geo,$a,$N+1);
v2assert(v2Status($r,'carina')==='UNKNOWN','loss of WLAN source demotes away, independent other sources not blocked');
$changed=$off;$changed['carina']['sourceKey']='WLAN:11111:22222';
[$r,$b]=v2Run($changed,$ssid,$geo,$a,$N+1);
v2assert(v2Status($r,'carina')==='UNKNOWN','replacement MAC source cannot inherit accepted OUT');
[$r,$b]=v2Run($off,$ssid,$geo,$a,$T-60);
v2assert(v2Status($r,'carina')==='UNKNOWN','future receipt/rollback not used');
$bad=JVResidentDecisionV2::zoneReceipt(['verified'=>true,'key'=>'GEOFENCY:48903:45439:39169:45666',
    'inside'=>false,'changedAt'=>$N,'updatedAt'=>$N-1],$N);
v2assert(!$bad['verified'],'inconsistent local change/update metadata fails closed');

// Canonical display path, no legacy stale-SSID fallthrough or alarm authority.
[$r]=v2Run($off,$ssid,$geo,[],$N);
$data=['schema'=>1,'authority'=>'CURRENT_STATUS_ONLY_SAFE_HTML_TILE',
    'residentDecisionV2'=>$r,'carinaLastWifiEvent'=>['status'=>'LAST_WIFI_EVENT_HOME']];
$compact=JVResidentTileDashboard::compactState($data,$N);
v2assert($compact['people']['carina']['status']==='Abwesend'
    &&JVResidentDecisionV2::displayString($compact['people']['carina'])==='ABWESEND (Indizien, nicht zertifiziert)'
    &&$compact['mayArmAlarm']===false&&$compact['houseEmptyCertified']===false
    &&$r['mayChangeOtherModules']===false,'same decision, no alarm or actuator authority');
v2assert(str_contains(JVResidentTileDashboard::renderCompact($data,$N),'Abwesend'),'HTML canonical decision');
$data['residentDecisionV2']=null;
v2assert(JVResidentTileDashboard::compactState($data,$N)['people']['carina']['status']==='Unklar',
    'malformed V2 report fails closed, no old iPhone HOME fallback');
// A passenger leaves in someone else's vehicle. Own-car Bluetooth is
// deliberately absent from the inputs; two local phone-zone OUTs suffice
// with verified lost HOME WLAN, even when HOME zone itself is stuck true.
function v2Tor(int $id,bool $inside,int $at,int $now):array {
    return JVResidentDecisionV2::zoneReceipt(['verified'=>true,
        'key'=>'GEOFENCY:48903:45439:'.$id.':45666','inside'=>$inside,
        'changedAt'=>$at,'updatedAt'=>$at],$now);
}
$P=$T+3600;
$homeC=v2Zone('carina',true,$P-900,$P);
$inner=v2Tor(17214,false,$P-90,$P);
$outer=v2Tor(59214,false,$P-35,$P);
$pair=JVResidentDecisionV2::carinaZoneWithTor($homeC,$inner,$outer,$P);
v2assert($pair['inside']===false&&$pair['at']===$P-35
    &&$pair['basis']==='LOCAL_CARINA_TOR_ZONE_PAIR_OUT','450 then 550 departure independent of vehicle');
$passMac=['carina'=>v2Mac('carina',false,$P-600,$P),
    'johannes'=>v2Mac('johannes',true,$P-2,$P)];
[$x,$prior,$v]=v2Run($passMac,[],['carina'=>$pair],[],$P);
v2assert(v2Status($x,'carina')==='UNKNOWN','new pair must stabilize');
[$x,$prior,$v]=v2Run($passMac,[],['carina'=>$pair],$prior,$P+180,$v);
v2assert(v2Status($x,'carina')==='AWAY'&&$x['people']['carina']['zoneEvidenceBasis']==='LOCAL_CARINA_TOR_ZONE_PAIR_OUT',
    'passenger with lost WLAN now away without BT');
$long=$P+6*3600+500;
[$x,$prior,$v]=v2Run($passMac,[],['carina'=>$pair],$prior,$long,$v);
v2assert(v2Status($x,'carina')==='AWAY'&&$x['people']['carina']['awayRetained'],'paired OUT retained over six hours');
[$x]=v2Run($passMac,[],['carina'=>$pair],[],$long);
v2assert(v2Status($x,'carina')==='UNKNOWN','old tor pair is not reactivated on new installation');
$in=JVResidentDecisionV2::carinaZoneWithTor($homeC,$inner,v2Tor(59214,true,$long,$long),$long);
[$x,$returnPrior,$returnVisu]=v2Run($passMac,[],['carina'=>$in],$prior,$long,$v);
v2assert(v2Status($x,'carina')==='AWAY'&&$x['people']['carina']['torDriveByGrace'],
    'wide-zone reentry alone starts bounded grace, not HOME');
$wifireturn=$passMac;$wifireturn['carina']=v2Mac('carina',true,$long+1,$long+2);
[$x]=v2Run($wifireturn,[],['carina'=>$in],$returnPrior,$long+2,$returnVisu);
v2assert(v2Status($x,'carina')==='HOME','genuine new HOME wifi confirms return immediately despite grace');
[$x,$returnPrior,$returnVisu]=v2Run($passMac,[],['carina'=>$in],$returnPrior,$long+301,$returnVisu);
v2assert(v2Status($x,'carina')==='UNKNOWN','prolonged reentry without HOME wifi ends grace, not HOME');
[$x]=v2Run($passMac,[],['carina'=>$pair],$returnPrior,$long+310,$returnVisu);
v2assert(v2Status($x,'carina')==='UNKNOWN','replayed fallback OUT stays revoked after IN');

// Realistic pass-through: established OUT, two IN flags in same second,
// inner and outer OUT again 91 seconds later. Never infer a return home.
$B=$P+1800;
[$x,$driveState,$driveVisu]=v2Run($passMac,[],['carina'=>$pair],[], $P+180);
v2assert(v2Status($x,'carina')==='AWAY','pass-through initial away');
$driveIn=JVResidentDecisionV2::carinaZoneWithTor($homeC,
    v2Tor(17214,true,$B,$B),v2Tor(59214,true,$B,$B),$B);
[$x,$driveState,$driveVisu]=v2Run($passMac,[],['carina'=>$driveIn],$driveState,$B,$driveVisu);
v2assert(v2Status($x,'carina')==='AWAY'&&$x['people']['carina']['torDriveByGrace'],'brief drive-through does not erase away');
$driveOut=JVResidentDecisionV2::carinaZoneWithTor($homeC,
    v2Tor(17214,false,$B+91,$B+91),v2Tor(59214,false,$B+91,$B+91),$B+91);
[$x,$driveState,$driveVisu]=v2Run($passMac,[],['carina'=>$driveOut],$driveState,$B+91,$driveVisu);
v2assert(v2Status($x,'carina')==='AWAY','paired reexit retains independently accepted away during stabilization');
[$x,$driveState,$driveVisu]=v2Run($passMac,[],['carina'=>$driveOut],$driveState,$B+211,$driveVisu);
v2assert(v2Status($x,'carina')==='AWAY'&&!$x['people']['carina']['torDriveByGrace']
    &&$x['people']['carina']['zoneReceiptAt']===$B+91,'new pair accepted without transient unknown');

// A second inner IN must not extend the five-minute return-grace timer.
[$x,$stay,$vv]=v2Run($passMac,[],['carina'=>$pair],[],$P+180);
$first=JVResidentDecisionV2::carinaZoneWithTor($homeC,$inner,v2Tor(59214,true,$B,$B),$B);
[$x,$stay,$vv]=v2Run($passMac,[],['carina'=>$first],$stay,$B,$vv);
$second=JVResidentDecisionV2::carinaZoneWithTor($homeC,v2Tor(17214,true,$B+290,$B+290),
    v2Tor(59214,true,$B,$B+290),$B+290);
[$x,$stay,$vv]=v2Run($passMac,[],['carina'=>$second],$stay,$B+290,$vv);
v2assert(v2Status($x,'carina')==='AWAY','later inner IN does not cut short original grace');
[$x]=v2Run($passMac,[],['carina'=>$second],$stay,$B+301,$vv);
v2assert(v2Status($x,'carina')==='UNKNOWN','later inner IN does not extend original grace');
// Actual new primary HOME IN defeats even outstanding drive-by grace.
$freshHome=v2Zone('carina',true,$B+30,$B+30);
[$x]=v2Run($passMac,[],['carina'=>$freshHome],$stay,$B+30,$vv);
v2assert(v2Status($x,'carina')==='UNKNOWN','actual primary HOME IN is not held as away');
$simultaneous=JVResidentDecisionV2::carinaZoneWithTor($homeC,v2Tor(17214,false,$P-35,$P),$outer,$P);
v2assert($simultaneous['inside']===false,'same-second batched exits accepted');
foreach([
    [v2Tor(17214,true,$P-90,$P),$outer],
    [$inner,v2Tor(59214,true,$P-35,$P)],
    [$inner,v2Tor(59214,false,$P-120,$P)],
    [v2Tor(17214,false,$P-800,$P),$outer],
    [$inner,v2Tor(12345,false,$P-35,$P)],
    [[], $outer],
    [v2Tor(17214,false,$P+99,$P),$outer]
] as [$i,$o]) {
    $z=JVResidentDecisionV2::carinaZoneWithTor($homeC,$i,$o,$P);
    v2assert($z['inside']===true,'missing/conflicting/unordered/old/mismatched pair never proves OUT');
}
$primaryOUT=v2Zone('carina',false,$P-400,$P);
v2assert(JVResidentDecisionV2::carinaZoneWithTor($primaryOUT,$inner,$outer,$P)===$primaryOUT,
    'real primary HOME OUT preserved without changing its meaning');
$newHome=v2Zone('carina',true,$P-5,$P);
v2assert(JVResidentDecisionV2::carinaZoneWithTor($newHome,$inner,$outer,$P)===$newHome,
    'newer HOME zone IN supersedes historical tor OUT');
$conf=$passMac;$conf['carina']=v2Mac('carina',true,$P-10,$P);
[$x]=v2Run($conf,[],['carina'=>$pair],[],$P);
v2assert(v2Status($x,'carina')==='HOME','genuinely later confirmed WLAN supersedes fallback OUT');
$conf['carina']=v2Mac('carina',true,$P-40,$P);
[$x]=v2Run($conf,[],['carina'=>$pair],[],$P);
v2assert(v2Status($x,'carina')==='UNKNOWN','recent pre-OUT WLAN conflicts with pair');
[$x]=v2Run([],[],['carina'=>$pair],[],$P+180);
v2assert(v2Status($x,'carina')==='UNKNOWN','paired zone OUT cannot substitute for missing verified WLAN source');

echo "Resident V2 scenario and vehicle-independent passenger regressions PASS\n";
