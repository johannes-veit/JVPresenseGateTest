<?php
declare(strict_types=1);

/**
 * Separate, display-only resident decision. The existing safety/occupancy
 * engine is intentionally not an input/output of this decision.
 * A handset is not a person; no output grants alarm or actuator authority.
 */
final class JVResidentDecisionV2
{
    private const NEW_OUT_MAX_AGE = 21600;
    private const WIFI_MAX_AGE = 300;
    // iOS reports changes, not periodic heartbeats. One work shift may
    // outlast the live WLAN window; never promote an old HOME event.
    private const CARINA_WORK_EVENT_MAX_AGE = 86400;
    private const OUT_STABLE = 120;
    private const HISTORY_LIMIT = 96;
    private const CARINA_TOR_PAIR_MAX = 600;
    private const CARINA_TOR_RETURN_GRACE = 300;
    private const CARINA_HOME_KEY = 'GEOFENCY:48903:45439:39169:45666';
    private const CARINA_INNER_KEY = 'GEOFENCY:48903:45439:17214:45666';
    private const CARINA_OUTER_KEY = 'GEOFENCY:48903:45439:59214:45666';
    private const PEOPLE = ['johannes'=>'Johannes','carina'=>'Carina'];

    private static function validTime(mixed $at, int $now): bool
    {
        return is_int($at) && $at > 0 && $now > 0 && $at <= $now + 5;
    }

    /** Only the actual zone Boolean change receipt, not the global device timestamp. */
    public static function zoneReceipt(array $snapshot, int $now): array
    {
        $no = ['verified'=>false,'key'=>null,'inside'=>null,'at'=>null,
            'basis'=>'NO_VERIFIED_ZONE_RECEIPT'];
        if (($snapshot['verified']??false)!==true
            || !is_bool($snapshot['inside']??null)
            || !is_string($snapshot['key']??null)
            || preg_match('/^(EGI|GEOFENCY):(?:[1-9][0-9]*:){3}[1-9][0-9]*$/D',$snapshot['key'])!==1
            || !self::validTime($snapshot['changedAt']??null,$now)
            || !self::validTime($snapshot['updatedAt']??null,$now)
            || $snapshot['changedAt'] > $snapshot['updatedAt']) return $no;
        return ['verified'=>true,'key'=>$snapshot['key'],'inside'=>$snapshot['inside'],
            'at'=>$snapshot['changedAt'],'basis'=>'LOCAL_ZONE_BOOLEAN_CHANGED_RECEIPT'];
    }

    /**
     * Independent phone departure, even as a passenger or on foot.
     * Same known iPhone/device, two verified local Boolean changes.
     * Existing actual HOME-zone OUT remains authoritative and unchanged.
     * Neither a vehicle, a push nor a motor command is evidence here.
     * A later IN in either outer zone starts a possible return, not HOME.
     */
    public static function carinaZoneWithTor(array $home,array $inner,array $outer,int $now): array
    {
        if(!self::validZone($home,'carina',$now)
            ||($home['basis']??null)!=='LOCAL_ZONE_BOOLEAN_CHANGED_RECEIPT'
            ||$home['key']!==self::CARINA_HOME_KEY
            ||$home['inside']!==true) return $home;
        if(!self::validZone($inner,'carina',$now)||!self::validZone($outer,'carina',$now)
            ||($inner['basis']??null)!=='LOCAL_ZONE_BOOLEAN_CHANGED_RECEIPT'
            ||($outer['basis']??null)!=='LOCAL_ZONE_BOOLEAN_CHANGED_RECEIPT'
            ||$inner['key']!==self::CARINA_INNER_KEY||$outer['key']!==self::CARINA_OUTER_KEY)
            return $home;
        // The original, unchanged HOME indication may be stale. Require a
        // new paired OUT newer than it, in the observed 450->550m order
        // (same second permitted for batched delivery). No replay/history.
        if($inner['inside']===false&&$outer['inside']===false
            &&$inner['at']>$home['at']&&$outer['at']>=$inner['at']
            &&$outer['at']-$inner['at']<=self::CARINA_TOR_PAIR_MAX) {
            return ['verified'=>true,'key'=>$home['key'],'inside'=>false,'at'=>$outer['at'],
                'basis'=>'LOCAL_CARINA_TOR_ZONE_PAIR_OUT','homeAt'=>$home['at']];
        }
        // Mark a possible re-entry; evaluate() handles bounded drive-by grace. Never turn
        // a real HOME-zone OUT into IN just because the larger zone is IN.
        $inTimes=[];
        foreach([$inner,$outer] as $entry)
            if($entry['inside']===true&&$entry['at']>$home['at'])$inTimes[]=$entry['at'];
        $inAt=$inTimes!==[]?max($inTimes):0;
        if($inAt>$home['at']) {
            return ['verified'=>true,'key'=>$home['key'],'inside'=>true,'at'=>$inAt,
                'basis'=>'LOCAL_CARINA_TOR_ZONE_IN','homeAt'=>$home['at'],'firstInAt'=>min($inTimes)];
        }
        return $home;
    }

    /**
     * The same logical phone key covers the two fixed Johannes sources.
     * Each actual EGI receipt retains its meaning; GPS OUT is only a
     * geographically qualified alternative. A newer IN always wins ties.
     */
    public static function johannesZoneWithGps(array $egi,array $gps,int $now):array
    {
        $key='JPHONE:35965:50000:41869:28055';
        $base=[];
        if(self::validZone($egi,'johannes',$now)&&($egi['key']??null)==='EGI:35965:50000:41869:28055'
            &&($egi['basis']??null)==='LOCAL_ZONE_BOOLEAN_CHANGED_RECEIPT'){
            $base=$egi;$base['key']=$key;
        }
        if(!self::validZone($gps,'johannes',$now)||($gps['key']??null)!==$key
            ||($gps['gpsKey']??null)!=='JGPS:25009:23660:30894:18696')return $base;
        if($base===[]||$gps['at']>$base['at'])return $gps;
        if($gps['at']===$base['at']&&$base['inside']!==$gps['inside'])
            return $base['inside']===true?$base:$gps;
        return $base;
    }

    private static function validZone(array $row,string $person,int $now): bool
    {
        $prefix=$person==='johannes'?'EGI:':'GEOFENCY:';
        return ($row['verified']??false)===true
            && is_string($row['key']??null)
            && (str_starts_with($row['key'],$prefix)
                ||($person==='johannes'&&$row['key']==='JPHONE:35965:50000:41869:28055'))
            && preg_match('/^(EGI|GEOFENCY|JPHONE):(?:[1-9][0-9]*:){3}[1-9][0-9]*$/D',$row['key'])===1
            && is_bool($row['inside']??null) && self::validTime($row['at']??null,$now)
            && (($row['basis']??null)==='LOCAL_ZONE_BOOLEAN_CHANGED_RECEIPT'
                || ($person==='johannes'&&$row['key']==='JPHONE:35965:50000:41869:28055'
                    &&($row['gpsKey']??null)==='JGPS:25009:23660:30894:18696'
                    && (($row['basis']??null)==='LOCAL_JOHANNES_GPS_OUT'&&$row['inside']===false
                        ||($row['basis']??null)==='LOCAL_JOHANNES_GPS_RETURN_UNCONFIRMED'&&$row['inside']===true))
                || ($person==='carina'&&$row['key']===self::CARINA_HOME_KEY
                    && self::validTime($row['homeAt']??null,$now)&&$row['homeAt']<$row['at']
                    && (($row['basis']??null)==='LOCAL_CARINA_TOR_ZONE_PAIR_OUT'&&$row['inside']===false
                        || ($row['basis']??null)==='LOCAL_CARINA_TOR_ZONE_IN'&&$row['inside']===true
                            &&self::validTime($row['firstInAt']??null,$now)
                            &&$row['firstInAt']>$row['homeAt']&&$row['firstInAt']<=$row['at'])));
    }

    public static function evaluate(array $visu,array $wlan,array $work,array $zones,
        array $previous,int $now,array $departure=[]): array
    {
        $report=['schema'=>1,'authority'=>'RESIDENT_DECISION_V2_DISPLAY_ONLY','evaluatedAt'=>$now,
            'people'=>[],'history'=>[],'mayArmAlarm'=>false,'mayChangeOtherModules'=>false,
            'mayCertifyHouseEmpty'=>false,'mayCertifyPersonLocation'=>false,
            'vehicleIntegration'=>'JOHANNES_LOCAL_PHONE_GPS_CONTEXT_ONLY_NO_VEHICLE_OR_PERSON_CERTIFICATION'];
        $next=['schema'=>1,'people'=>[],'history'=>[]];
        $visuOK=($visu['schema']??null)===1
            && ($visu['authority']??null)==='RESIDENT_PHONE_VISU_HINTS_READ_ONLY';
        $wlanOK=($wlan['schema']??null)===1
            && ($wlan['authority']??null)==='EXISTING_WLAN_MAC_HINTS_READ_ONLY'
            && ($wlan['enabled']??false)===true;
        $workOK=($work['schema']??null)===1
            && ($work['authority']??null)==='PHONE_CURRENT_SSID_READ_ONLY_WORK_CONTEXT'
            && ($work['enabled']??false)===true;
        $priorOK=($previous['schema']??null)===1;
        $history=$priorOK&&is_array($previous['history']??null)?$previous['history']:[];
        // Strict bounded, enum-only journal; never emit arbitrary stored text.
        foreach(array_slice($history,-self::HISTORY_LIMIT) as $h) {
            if(is_array($h)&&is_string($h['person']??null)&&isset(self::PEOPLE[$h['person']])
                && self::validTime($h['at']??null,$now)
                && in_array($h['status']??null,['HOME','WORK','AWAY','UNKNOWN'],true)
                && in_array($h['reason']??null,self::reasons(),true)) {
                $entry=['person'=>$h['person'],'at'=>$h['at'],'status'=>$h['status'],'reason'=>$h['reason']];
                foreach(['evidenceAt','zoneReceiptAt','lastHomeMacAt'] as $k)
                    $entry[$k]=self::validTime($h[$k]??null,$now)?$h[$k]:null;
                $entry['zoneEvidenceBasis']=in_array($h['zoneEvidenceBasis']??null,[
                    'LOCAL_ZONE_BOOLEAN_CHANGED_RECEIPT','LOCAL_CARINA_TOR_ZONE_PAIR_OUT','LOCAL_CARINA_TOR_ZONE_IN',
                    'LOCAL_JOHANNES_GPS_OUT','LOCAL_JOHANNES_GPS_RETURN_UNCONFIRMED'],true)
                    ?$h['zoneEvidenceBasis']:null;
                $entry['torDriveByGrace']=($h['torDriveByGrace']??false)===true;
                $next['history'][]=$entry;
            }
        }
        foreach(self::PEOPLE as $person=>$name) {
            $p=$visuOK&&is_array($visu['people'][$person]??null)?$visu['people'][$person]:[];
            $w=$wlanOK&&is_array($wlan['people'][$person]??null)?$wlan['people'][$person]:[];
            $s=$workOK&&is_array($work['people'][$person]??null)?$work['people'][$person]:[];
            $g=is_array($zones[$person]??null)?$zones[$person]:[];
            $old=$priorOK&&is_array($previous['people'][$person]??null)?$previous['people'][$person]:[];
            $state=['zoneKey'=>null,'zoneAt'=>null,'zoneInside'=>null,
                'acceptedOutAt'=>null,'acceptedMacKey'=>null,'revokedOutAt'=>null,
                'acceptedZoneBasis'=>null,'torInsideSince'=>null,'status'=>'UNKNOWN','reason'=>'NO_CURRENT_EVIDENCE'];
            // Keep the source watermark even through read failures; old OUT
            // may not be resurrected after a later IN, WLAN confirmation or clock rollback.
            if (is_string($old['zoneKey']??null)
                && is_int($old['zoneAt']??null)&&$old['zoneAt']>0
                && is_bool($old['zoneInside']??null)) {
                $state['zoneKey']=$old['zoneKey'];$state['zoneAt']=$old['zoneAt'];
                $state['zoneInside']=$old['zoneInside'];
                foreach(['acceptedOutAt','revokedOutAt'] as $k)
                    if(is_int($old[$k]??null)&&$old[$k]===$state['zoneAt'])
                        $state[$k]=$old[$k];
                if($state['acceptedOutAt']!==null&&is_string($old['acceptedMacKey']??null)
                    &&preg_match('/^WLAN:[1-9][0-9]*:[1-9][0-9]*$/D',$old['acceptedMacKey'])===1)
                    $state['acceptedMacKey']=$old['acceptedMacKey'];
                else $state['acceptedOutAt']=null;
            }
            // Return to the wider 450/550m area is not return home. Only an
            // already corroborated pair OUT can get a short, bounded drive-by
            // grace. A later real HOME-zone receipt or WLAN always wins.
            $torGrace=false;$torSince=null;
            if($person==='carina'&&($old['status']??null)==='AWAY'
                &&($old['acceptedZoneBasis']??null)==='LOCAL_CARINA_TOR_ZONE_PAIR_OUT'
                &&$state['acceptedOutAt']!==null&&$state['acceptedMacKey']!==null
                &&self::validTime($state['acceptedOutAt'],$now)
                &&self::validZone($g,$person,$now)&&$g['key']===$state['zoneKey']
                &&self::validTime($g['homeAt']??null,$now)&&$g['homeAt']<$state['acceptedOutAt']
                &&$g['at']>$state['acceptedOutAt']) {
                $saved=$old['torInsideSince']??null;
                if(!self::validTime($saved,$now)||$saved<=$state['acceptedOutAt'])$saved=null;
                if($g['basis']==='LOCAL_CARINA_TOR_ZONE_IN') {
                    $first=$g['firstInAt']>$state['acceptedOutAt']?$g['firstInAt']:$g['at'];
                    $torSince=$saved===null?$first:min($saved,$first);
                    $torGrace=$now-$torSince<self::CARINA_TOR_RETURN_GRACE;
                } elseif($g['basis']==='LOCAL_CARINA_TOR_ZONE_PAIR_OUT'&&$saved!==null
                    &&$g['at']>=$saved&&$g['at']-$saved<self::CARINA_TOR_RETURN_GRACE
                    &&$now-$g['at']<self::OUT_STABLE) {
                    // A witnessed brief drive-through has ended. Keep the
                    // established OUT only until the new pair stabilizes.
                    $torSince=$saved;$torGrace=true;
                }
                if($torGrace) {
                    $g=['verified'=>true,'key'=>$state['zoneKey'],'inside'=>false,
                        'at'=>$state['acceptedOutAt'],'basis'=>'LOCAL_CARINA_TOR_ZONE_PAIR_OUT',
                        'homeAt'=>$g['homeAt']];
                }
            }
            $geoValid=self::validZone($g,$person,$now);
            if(is_int($old['zoneAt']??null)&&$old['zoneAt']>$now+5) $geoValid=false;
            if($geoValid) {
                if($state['zoneKey']===$g['key'] &&
                    ($g['at']<$state['zoneAt'] ||
                     ($g['at']===$state['zoneAt'] && $g['inside']!==$state['zoneInside']))) {
                    $geoValid=false; // out-of-order state or inconsistent snapshot
                } elseif($state['zoneKey']!==$g['key'] || $state['zoneAt']!==$g['at']) {
                    $rebound=$state['zoneKey']!==null&&$state['zoneKey']!==$g['key'];
                    $state['zoneKey']=$g['key'];$state['zoneAt']=$g['at'];
                    $state['zoneInside']=$g['inside'];
                    $state['acceptedOutAt']=null;$state['acceptedMacKey']=null;
                    $state['revokedOutAt']=$rebound&&!$g['inside']?$g['at']:null;
                }
            }
            // Distinct per-phone source identity is required by upstream
            // evaluators. Never use a missing/invalid MAC binding as absence.
            $macValid=($w['validatedExistingVariablePair']??false)===true
                && is_string($w['sourceKey']??null)
                && preg_match('/^WLAN:[1-9][0-9]*:[1-9][0-9]*$/D',$w['sourceKey'])===1
                && is_bool($w['wlanBoolean']??null)
                && self::validTime($w['lastMacContactAt']??null,$now);
            $macAt=$macValid?$w['lastMacContactAt']:null;
            if($macValid&&$state['acceptedOutAt']!==null
                &&$state['acceptedMacKey']!==$w['sourceKey']) {
                $state['revokedOutAt']=$state['zoneAt'];
                $state['acceptedOutAt']=null;$state['acceptedMacKey']=null;
            }
            $ssidValid=($s['sourceVerified']??false)===true
                && is_string($s['sourceKey']??null)
                && preg_match('/^SSID:[1-9][0-9]*$/D',$s['sourceKey'])===1
                && self::validTime($s['sourceUpdatedAt']??null,$now);
            $ssidZone=$ssidValid
                ?(($s['homeSsidRecent']??false)===true?'HOME':
                    (($s['workRecent']??false)===true?'WORK':
                        ($s['lastWifiChangeZone']??null))):null;
            $ssidAt=in_array($ssidZone,['HOME','WORK'],true)?$s['sourceUpdatedAt']:null;
            $lastKnown=($p['lastKnownBoundToSource']??false)===true
                && in_array($p['lastKnownDeviceZone']??null,['HOME','WORK'],true)
                && self::validTime($p['lastKnownDeviceAt']??null,$now)
                ?$p['lastKnownDeviceAt']:null;
            $lastPositive=max($macAt??0,$ssidAt??0,$lastKnown??0);
            $decision=$p['decision']??'UNKNOWN';
            $basis=$p['deviceEvidenceReason']??null;
            $currentAt=null;$current=null;
            if($decision==='HOME_PHONE_CONFIRMED') {
                if($basis==='HOME_MAC_CONFIRMED' && $macValid && $w['wlanBoolean']===true)
                    $currentAt=$macAt;
                elseif($basis==='PHONE_HOME_SSID' && $ssidValid && $ssidZone==='HOME'
                    && ($s['homeSsidRecent']??false)===true) $currentAt=$ssidAt;
                $current='HOME';
            } elseif($decision==='WORK_PHONE_CONFIRMED' && $ssidValid && $ssidZone==='WORK'
                && ($s['workRecent']??false)===true) {
                $currentAt=$ssidAt;$current='WORK';
            }
            if($currentAt===null || $now-$currentAt>self::WIFI_MAX_AGE)
                $current=null;
            $outAt=$geoValid&&$g['inside']===false?$g['at']:null;
            // A later validated network observation permanently supersedes
            // the OUT, even after the WiFi observation itself ages out.
            if($state['zoneInside']===false && $lastPositive>0
                && $lastPositive>$state['zoneAt']) {
                $state['revokedOutAt']=$state['zoneAt'];
                $state['acceptedOutAt']=null;$state['acceptedMacKey']=null;
            }
            // Carina's personal iOS shortcut reports SSID changes, not
            // heartbeats. A last WORK event can remain a labelled display
            // indication through a shift, but must never reappear after
            // any later real OUT, HOME contact, disconnect or other SSID.
            $carinaWorkAt=null;
            if($person==='carina'){
                $blocked=is_int($old['carinaWorkBlockedThrough']??null)
                    &&$old['carinaWorkBlockedThrough']>0?$old['carinaWorkBlockedThrough']:0;
                // Migrate an existing V2 OUT watermark, including recent
                // historical decisions, rather than resurrect stale WORK
                // just because the phone later entered the broad area.
                if(($old['zoneInside']??null)===false&&is_int($old['zoneAt']??null))
                    $blocked=max($blocked,$old['zoneAt']);
                if($state['zoneInside']===false&&is_int($state['zoneAt']))$blocked=max($blocked,$state['zoneAt']);
                foreach($next['history'] as $entry)
                    if($entry['person']==='carina'&&$entry['status']==='AWAY'
                        &&is_int($entry['zoneReceiptAt']??null))
                        $blocked=max($blocked,$entry['zoneReceiptAt']);
                if($macValid)$blocked=max($blocked,$macAt);
                if($lastKnown!==null&&($p['lastKnownDeviceZone']??null)==='HOME')
                    $blocked=max($blocked,$lastKnown);
                $oldSSIDKey=is_string($old['carinaWorkSSIDKey']??null)
                    &&preg_match('/^SSID:[1-9][0-9]*$/D',$old['carinaWorkSSIDKey'])===1
                    ?$old['carinaWorkSSIDKey']:null;
                $oldSSIDAt=is_int($old['carinaWorkSSIDAt']??null)
                    &&$old['carinaWorkSSIDAt']>0?$old['carinaWorkSSIDAt']:0;
                $state['carinaWorkSSIDKey']=$oldSSIDKey;
                $state['carinaWorkSSIDAt']=$oldSSIDAt;
                $eventVerified=$ssidValid
                    &&($s['reportedSSIDKind']??null)==='NONEMPTY_OBSERVED'
                    &&($s['lastWifiChangeZone']??null)==='WORK'
                    &&($s['lastWifiChangeAt']??null)===$s['sourceUpdatedAt'];
                if($ssidValid){
                    $eventAt=$s['sourceUpdatedAt'];
                    if($oldSSIDKey!==null&&$oldSSIDKey!==$s['sourceKey'])
                        $blocked=max($blocked,$now); // no old value from a re-bound source
                    if($ssidZone!=='WORK')$blocked=max($blocked,$eventAt);
                    if($eventAt>=$oldSSIDAt){
                        $state['carinaWorkSSIDKey']=$s['sourceKey'];
                        $state['carinaWorkSSIDAt']=$eventAt;
                    }
                    if($eventVerified&&$eventAt>=$oldSSIDAt&&$eventAt>$blocked
                        &&$now-$eventAt<=self::CARINA_WORK_EVENT_MAX_AGE)
                        $carinaWorkAt=$eventAt;
                }
                $state['carinaWorkBlockedThrough']=$blocked;
            }
            $status='UNKNOWN';$reason='NO_CURRENT_EVIDENCE';$at=null;
            if(!$visuOK || $now<=0) {
                $reason='NO_CURRENT_EVIDENCE';
            } elseif(($p['wifiConflict']??false)===true || $decision==='CONFLICT') {
                $reason='WIFI_CONFLICT';
            } elseif($current!==null && $outAt!==null && $currentAt<=$outAt
                && $state['revokedOutAt']!==$outAt) {
                $reason='OUT_CONFLICT_WITH_RECENT_WIFI';
            } elseif($current!==null) {
                $status=$current;$at=$currentAt;
                $reason=$current==='HOME'?'CURRENT_HOME_WIFI':'CURRENT_WORK_WIFI';
            } elseif($carinaWorkAt!==null) {
                $status='WORK';$at=$carinaWorkAt;$reason='CARINA_WORK_WIFI_EVENT';
            } elseif($outAt!==null && $state['revokedOutAt']===$outAt) {
                $reason='OUT_SUPERSEDED_BY_WIFI';
            } elseif($outAt!==null && $macValid && $w['wlanBoolean']===false
                && $lastPositive<$outAt && $macAt<$outAt && $now-$macAt>self::WIFI_MAX_AGE
                && $now-$outAt>=self::OUT_STABLE
                && ($state['acceptedOutAt']===$outAt || $now-$outAt<=self::NEW_OUT_MAX_AGE)) {
                $state['acceptedOutAt']=$outAt;$state['acceptedMacKey']=$w['sourceKey'];
                $state['acceptedZoneBasis']=$g['basis'];
                $state['torInsideSince']=$torGrace?$torSince:null;
                $status='AWAY';$at=$outAt;$reason='PHONE_OUT_AND_HOME_WIFI_LOST';
            } elseif($outAt!==null && $now-$outAt>self::NEW_OUT_MAX_AGE) {
                $reason='STALE_ZONE_NO_CURRENT_WIFI';
            } elseif($outAt!==null) {
                $reason=$macValid?'OUT_AWAITING_CORROBORATION':'OUT_WIFI_SOURCE_UNVERIFIED';
            } elseif(!$geoValid) {
                $reason='ZONE_SOURCE_UNVERIFIED_NO_CURRENT_WIFI';
            } elseif($geoValid && $g['inside']===true) {
                $reason=$now-$g['at']>self::NEW_OUT_MAX_AGE
                    ?'STALE_ZONE_NO_CURRENT_WIFI':'SHARED_ZONE_IN_NOT_HOME_PROOF';
            }
            $state['status']=$status;$state['reason']=$reason;
            $state['torDriveByGrace']=$status==='AWAY'&&$torGrace;
            $state['zoneEvidenceBasis']=$geoValid?$g['basis']:null;
            $next['people'][$person]=$state;
            if(($old['status']??null)!==$status || ($old['reason']??null)!==$reason
                ||($old['torDriveByGrace']??false)!==$state['torDriveByGrace']
                ||($old['zoneEvidenceBasis']??null)!==$state['zoneEvidenceBasis']) {
                $next['history'][]=['person'=>$person,'at'=>$now,'status'=>$status,'reason'=>$reason,
                    'evidenceAt'=>$at,'zoneReceiptAt'=>$geoValid?$g['at']:null,'lastHomeMacAt'=>$macAt,
                    'zoneEvidenceBasis'=>$state['zoneEvidenceBasis'],'torDriveByGrace'=>$state['torDriveByGrace']];
            }
            $d=is_array($departure['people'][$person]??null)?$departure['people'][$person]:[];
            $report['people'][$person]=[
                'name'=>$name,'status'=>$status,'reason'=>$reason,'at'=>$at,
                'zoneSourceVerified'=>$geoValid,'zoneReceiptFresh'=>$geoValid&&$now-$g['at']<=self::NEW_OUT_MAX_AGE,
                'zoneReceiptAt'=>$geoValid?$g['at']:null,
                'zoneInside'=>$geoValid?$g['inside']:null,'lastHomeMacAt'=>$macAt,
                'zoneEvidenceBasis'=>$geoValid?$g['basis']:null,
                'torDriveByGrace'=>$status==='AWAY'&&$torGrace,
                'awayRetained'=>$status==='AWAY' && $now-$outAt>self::NEW_OUT_MAX_AGE,
                // P03 is a house/work corridor, never a property-exit or person proof.
                'anonymousP03Context'=>($departure['authority']??null)==='PHONE_DEPARTURE_CORRELATION_READ_ONLY'
                    && ($d['p03AnonymousExitNearby']??false)===true,
                'personLocationCertified'=>false
            ];
        }
        $next['history']=array_slice($next['history'],-self::HISTORY_LIMIT);
        $report['history']=$next['history'];
        return ['report'=>$report,'next'=>$next];
    }

    private static function reasons(): array
    {
        return ['NO_CURRENT_EVIDENCE','WIFI_CONFLICT','OUT_CONFLICT_WITH_RECENT_WIFI',
            'CURRENT_HOME_WIFI','CURRENT_WORK_WIFI','CARINA_WORK_WIFI_EVENT','OUT_SUPERSEDED_BY_WIFI',
            'PHONE_OUT_AND_HOME_WIFI_LOST','OUT_AWAITING_CORROBORATION',
            'OUT_WIFI_SOURCE_UNVERIFIED','ZONE_SOURCE_UNVERIFIED_NO_CURRENT_WIFI',
            'SHARED_ZONE_IN_NOT_HOME_PROOF','STALE_ZONE_NO_CURRENT_WIFI'];
    }

    /** One canonical compact representation for tile, strings and diagnostics. */
    public static function compact(array $report,int $now): array
    {
        $out=['schema'=>1,'authority'=>'COMPACT_PHONE_TILE_READ_ONLY','people'=>[],
            'currentPhoneMaxAgeSeconds'=>self::WIFI_MAX_AGE,'absenceIsHumanCertified'=>false,
            'houseEmptyCertified'=>false,'mayArmAlarm'=>false,'mayChangeOtherModules'=>false];
        $valid=($report['schema']??null)===1
            && ($report['authority']??null)==='RESIDENT_DECISION_V2_DISPLAY_ONLY'
            && self::validTime($report['evaluatedAt']??null,$now) && $now-$report['evaluatedAt']<=120
            && ($report['mayArmAlarm']??true)===false
            && ($report['mayChangeOtherModules']??true)===false;
        $labels=['HOME'=>['Zuhause','home','Heim-WLAN · Handy bestätigt'],
            'WORK'=>['In Firma','work','Firmen-WLAN · Handy bestätigt'],
            'AWAY'=>['Abwesend','away','Vermutet · Geofence OUT + Heim-WLAN weg'],
            'UNKNOWN'=>['Unklar','unknown','Kein aktueller eindeutiger Nachweis']];
        $unknownReasons=['WIFI_CONFLICT'=>'Widersprüchliche WLAN-Signale',
            'OUT_CONFLICT_WITH_RECENT_WIFI'=>'Geofence OUT · WLAN noch zu frisch',
            'OUT_AWAITING_CORROBORATION'=>'Geofence OUT · WLAN-Abgleich läuft',
            'OUT_WIFI_SOURCE_UNVERIFIED'=>'Geofence OUT · WLAN-Quelle fehlt',
            'OUT_SUPERSEDED_BY_WIFI'=>'Geofence OUT durch späteres WLAN entkräftet',
            'ZONE_SOURCE_UNVERIFIED_NO_CURRENT_WIFI'=>'Kein aktuelles WLAN · Geofence-Quelle ungeklärt',
            'SHARED_ZONE_IN_NOT_HOME_PROOF'=>'Im Haus-/Firmenbereich · Zuhause nicht belegt',
            'STALE_ZONE_NO_CURRENT_WIFI'=>'Geofence veraltet · kein aktuelles WLAN'];
        foreach(self::PEOPLE as $person=>$name) {
            $p=$valid&&is_array($report['people'][$person]??null)?$report['people'][$person]:[];
            $status=$p['status']??'UNKNOWN';
            if(!is_string($status)||!isset($labels[$status])) $status='UNKNOWN';
            $at=$p['at']??null;
            $eventWork=$person==='carina'&&$status==='WORK'
                &&($p['reason']??null)==='CARINA_WORK_WIFI_EVENT';
            if($status!=='UNKNOWN'&&(!self::validTime($at,$now)
                || (in_array($status,['HOME','WORK'],true)&&$now-$at>($eventWork?self::CARINA_WORK_EVENT_MAX_AGE:self::WIFI_MAX_AGE))
                || ($status==='AWAY'&&($p['reason']??null)!=='PHONE_OUT_AND_HOME_WIFI_LOST')))
                $status='UNKNOWN';
            [$label,$style,$reason]=$labels[$status];
            if($status==='WORK'&&$eventWork)$reason='Firmen-WLAN · letzte iPhone-Wechselmeldung';
            if($status==='UNKNOWN'&&is_string($p['reason']??null)&&isset($unknownReasons[$p['reason']]))
                $reason=$unknownReasons[$p['reason']];
            if($status==='AWAY'&&($p['zoneEvidenceBasis']??null)==='LOCAL_CARINA_TOR_ZONE_PAIR_OUT')
                $reason='Vermutet · 450/550-m-Zonen OUT + Heim-WLAN weg';
            if($status==='AWAY'&&($p['zoneEvidenceBasis']??null)==='LOCAL_JOHANNES_GPS_OUT')
                $reason='Vermutet · GPS-Abfahrt + Heim-WLAN weg';
            if($status==='AWAY'&&($p['awayRetained']??false)===true)
                $reason='Vermutet · letzter OUT, keine Rückkehr erkannt';
            if($status==='AWAY'&&($p['torDriveByGrace']??false)===true)
                $reason='Vermutet · Torzone betreten, Heimkehr noch nicht bestätigt';
            $out['people'][$person]=['name'=>$name,'status'=>$label,'style'=>$style,
                'reason'=>$reason,'at'=>$status==='UNKNOWN'?null:$at,
                'eventOnlyLastWifiNotCurrentProof'=>$status==='WORK'&&$eventWork,
                'humanPresenceOrAbsenceCertified'=>false,'safeForAlarmActions'=>false];
        }
        return $out;
    }

    public static function displayString(array $p): string
    {
        return match($p['status']??'Unklar'){
            'Zuhause'=>'ZUHAUSE (Handy-WLAN bestätigt)',
            'In Firma'=>($p['eventOnlyLastWifiNotCurrentProof']??false)===true
                ?'FIRMA (letzte iPhone-WLAN-Meldung)':'FIRMA (Handy-WLAN bestätigt)',
            'Abwesend'=>'ABWESEND (Indizien, nicht zertifiziert)',
            default=>'NICHT BESTÄTIGT'
        };
    }
}
