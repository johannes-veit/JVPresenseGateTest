<?php
declare(strict_types=1);

// Real module adapter integration test. EgiGeoZone has ONE device-global
// Timestamp and separate zone booleans. Its webhook writes Timestamp BEFORE
// the zone boolean of the actual event. A different zone must not lend its
// timestamp to an older Zuhause flag, even just a few seconds later.
class IPSModule {
    private array $properties=[];
    public array $registered=[];
    public function Create():void {}
    public function RegisterPropertyBoolean(string $n,bool $v):void{$this->properties[$n]=$v;}
    public function RegisterPropertyInteger(string $n,int $v):void{$this->properties[$n]=$v;}
    public function RegisterPropertyString(string $n,string $v):void{$this->properties[$n]=$v;}
    public function ReadPropertyInteger(string $n):int{return (int)($this->properties[$n]??0);}
    public function ReadPropertyString(string $n):string{return (string)($this->properties[$n]??'');}
    public function RegisterAttributeString(string $n,string $v):void{}
    public function RegisterVariableString(string $n,string $label,string $profile,int $sort):void{
        $this->registered[]=$n;
    }
    public function RegisterVariableBoolean(string $n,string $label,string $profile,int $sort):void{
        $this->registered[]=$n;
    }
    public function RegisterTimer(string $n,int $time,string $code):void{}
}
function IPS_VariableExists(int $id):bool{
    return in_array($id,[41869,28055,39169,45666,17214,59214],true);
}
function IPS_GetInstance(int $id):array{
    if($id===48903)return ['ModuleInfo'=>[
        'ModuleID'=>'{0100CA50-D2DA-11E4-8830-0800200C9A66}'
    ]];
    throw new RuntimeException('unexpected foreign instance');
}
function IPS_GetObject(int $id):array{
    return ['ParentID'=>$GLOBALS['egiz_objects'][$id]??0];
}
function IPS_GetName(int $id):string{
    return $GLOBALS['egiz_names'][$id]??'';
}
function IPS_GetVariable(int $id):array{
    return $GLOBALS['egiz_variables'][$id]??[];
}
function GetValue(int $id):mixed{
    return $GLOBALS['egiz_values'][$id]??null;
}
require_once dirname(__DIR__).'/JVPresenceIdentityShadow/module.php';
function egiShareAssert(bool $valid,string $case):void{
    if(!$valid)throw new RuntimeException('EGI_SHARED_TIMESTAMP '.$case);
}
$GLOBALS['egiz_objects']=[50000=>35965,41869=>50000,28055=>50000];
$GLOBALS['egiz_names']=[41869=>'Zuhause',28055=>'Timestamp'];
$GLOBALS['egiz_values']=[41869=>true,28055=>1792700002];
$GLOBALS['egiz_variables']=[
    41869=>['VariableType'=>0,'VariableUpdated'=>1792700000],
    28055=>['VariableType'=>1,'VariableUpdated'=>1792700002]
];
$m=new JVPresenceIdentityShadow();
$m->Create();
$read=new ReflectionMethod(JVPresenceIdentityShadow::class,
    'readExistingJohannesEgiGeoZone');

// Home event t=0, OTHER ZONE "Schiebetor" event t=2.
// Old symmetric 60-second rule wrongly accepts the OTHER zone timestamp as
// a fresh HOME timestamp. The new rule rejects it, fail-closed.
$result=$read->invoke($m);
egiShareAssert(($result['verified']??false)===false,
    'other-zone Timestamp newer than Zuhause boolean must never be paired');

// Genuine Zuhause event: timestamp SetValue is executed first, then HOME
// boolean SetValue, preserving object metadata order.
$GLOBALS['egiz_variables'][41869]['VariableUpdated']=1792700003;
$result=$read->invoke($m);
egiShareAssert(($result['verified']??false)===true
    &&$result['inside']===true
    &&$result['timestamp']===1792700002
    &&$result['sourceKey']==='EGI:35965:50000:41869:28055',
    'genuine ordered HOME SetValue pair accepted, existing IDs preserved');

// Legitimate zone can take a little processing time but cannot borrow
// a timestamp from many seconds earlier.
$GLOBALS['egiz_variables'][41869]['VariableUpdated']=1792700007;
egiShareAssert(($read->invoke($m)['verified']??false)===true,
    'sequential real webhook updates within five seconds accepted');
$GLOBALS['egiz_variables'][41869]['VariableUpdated']=1792700008;
egiShareAssert(($read->invoke($m)['verified']??false)===false,
    'six-second mismatch is not a trusted same-request pair');

// The historical adapter accepted missing update metadata. That is
// unsafe with two zones, so fail closed rather than invent event lineage.
unset($GLOBALS['egiz_variables'][41869]['VariableUpdated']);
egiShareAssert(($read->invoke($m)['verified']??false)===false,
    'missing zone update metadata is not verified');
$GLOBALS['egiz_variables'][41869]['VariableUpdated']=1792700003;
unset($GLOBALS['egiz_variables'][28055]['VariableUpdated']);
egiShareAssert(($read->invoke($m)['verified']??false)===false,
    'missing global Timestamp metadata is not verified');
$GLOBALS['egiz_variables'][28055]['VariableUpdated']=1792700002;

// A removed, renamed or reassigned object cannot be trusted.
$GLOBALS['egiz_names'][41869]='TestGeoZone';
egiShareAssert(($read->invoke($m)['verified']??false)===false,
    'wrong renamed geofence ID does not silently change source identity');
$GLOBALS['egiz_names'][41869]='Zuhause';
$GLOBALS['egiz_objects'][41869]=90000;
egiShareAssert(($read->invoke($m)['verified']??false)===false,
    'reparented geofence variable is rejected');
$GLOBALS['egiz_objects'][41869]=50000;
$GLOBALS['egiz_variables'][41869]['VariableType']=1;
egiShareAssert(($read->invoke($m)['verified']??false)===false,
    'wrong boolean type rejected');

// The separately installed official Geofency iPhone module uses the
// exact same Timestamp-then-zone write order. One recent OTHER-ZONE event
// cannot be interpreted as Carina's new Zuhause event, either.
$GLOBALS['egiz_objects'] += [45439=>48903,39169=>45439,45666=>45439];
$GLOBALS['egiz_names'][39169]='Zuhause';
$GLOBALS['egiz_names'][45666]='Timestamp';
$GLOBALS['egiz_values'][39169]=true;
$GLOBALS['egiz_values'][45666]=1792700002;
$GLOBALS['egiz_variables'][39169]=['VariableType'=>0,
    'VariableUpdated'=>1792700000];
$GLOBALS['egiz_variables'][45666]=['VariableType'=>1,
    'VariableUpdated'=>1792700002];
$readCarina=new ReflectionMethod(JVPresenceIdentityShadow::class,
    'readCarinaGeofencySnapshot');
$carina=$readCarina->invoke($m);
egiShareAssert(($carina['verified']??false)===false
    &&$carina['selectionStatus']==='OTHER_GEOFENCE_TIMESTAMP',
    'Carina other geofence timestamp two seconds later rejected');
$GLOBALS['egiz_variables'][39169]['VariableUpdated']=1792700003;
$carina=$readCarina->invoke($m);
egiShareAssert(($carina['verified']??false)===true
    &&$carina['inside']===true
    &&$carina['sourceKey']==='GEOFENCY:48903:45439:39169:45666',
    'Carina real same-webhook order accepted with existing fixed IDs');
unset($GLOBALS['egiz_variables'][39169]['VariableUpdated']);
egiShareAssert(($readCarina->invoke($m)['verified']??false)===false,
    'Carina missing metadata cannot forge latest zone event');

egiShareAssert(count($m->registered)===7,
    'no new Symcon variables, events, timers or foreign writes');
// V2 display-only receipt retains the HOME flag's actual local change time.
// A global timestamp from the outer zone cannot refresh or invalidate it.
$receiptReader=new ReflectionMethod(JVPresenceIdentityShadow::class,'readResidentZoneReceipt');
$now=1792701000;
$GLOBALS['egiz_objects'][41869]=50000;
$GLOBALS['egiz_names'][41869]='Zuhause';
$GLOBALS['egiz_values'][41869]=false;
$GLOBALS['egiz_variables'][41869]=['VariableType'=>0,'VariableChanged'=>$now-600,'VariableUpdated'=>$now-600];
$GLOBALS['egiz_variables'][28055]=['VariableType'=>1,'VariableUpdated'=>$now-1];
$GLOBALS['egiz_values'][28055]=$now-1;
$local=$receiptReader->invoke($m,'johannes',$now);
egiShareAssert(($local['verified']??false)===true&&$local['inside']===false
    &&$local['at']===$now-600,
    'V2 retains local HOME OUT specifically, never borrows app timestamp');
$GLOBALS['egiz_variables'][41869]['VariableUpdated']=$now-2;
$local=$receiptReader->invoke($m,'johannes',$now);
egiShareAssert(($local['at']??null)===$now-600,'duplicate Boolean write never refreshes change timestamp');
$GLOBALS['egiz_variables'][41869]['VariableChanged']=$now+500;
egiShareAssert(($receiptReader->invoke($m,'johannes',$now)['verified']??false)===false,
    'future/inconsistent local metadata rejected');
$GLOBALS['egiz_objects'][41869]=90000;
egiShareAssert(($receiptReader->invoke($m,'johannes',$now)['verified']??false)===false,
    'reparented source cannot supply V2 evidence');
// Actual module adapter: two additional same-device phone fences, no
// foreign actions/configuration and no dependence on vehicle ownership.
$GLOBALS['egiz_objects'] += [17214=>45439,59214=>45439];
$GLOBALS['egiz_names'] += [17214=>'Tore 300m',59214=>'Tore 500m'];
$GLOBALS['egiz_values'][39169]=true;
$GLOBALS['egiz_values'][17214]=false;
$GLOBALS['egiz_values'][59214]=false;
$GLOBALS['egiz_variables'][39169]=['VariableType'=>0,'VariableChanged'=>$now-900,'VariableUpdated'=>$now-900];
$GLOBALS['egiz_variables'][17214]=['VariableType'=>0,'VariableChanged'=>$now-250,'VariableUpdated'=>$now-250];
$GLOBALS['egiz_variables'][59214]=['VariableType'=>0,'VariableChanged'=>$now-200,'VariableUpdated'=>$now-200];
$extended=new ReflectionMethod(JVPresenceIdentityShadow::class,'readCarinaResidentZone');
$pair=$extended->invoke($m,$now);
egiShareAssert(($pair['basis']??null)==='LOCAL_CARINA_TOR_ZONE_PAIR_OUT'
    &&$pair['inside']===false&&$pair['at']===$now-200,
    'same validated iPhone device ordered pair accessed read-only');
$GLOBALS['egiz_objects'][59214]=12345;
$pair=$extended->invoke($m,$now);
egiShareAssert(($pair['inside']??null)===true,'reparented outer fence cannot imply OUT');
$GLOBALS['egiz_objects'][59214]=45439;
$GLOBALS['egiz_names'][17214]='Wrong zone';
$pair=$extended->invoke($m,$now);
egiShareAssert(($pair['inside']??null)===true,'renamed inner fence cannot imply OUT');
$GLOBALS['egiz_names'][17214]='Tore 300m';
$GLOBALS['egiz_values'][59214]=true;
$GLOBALS['egiz_variables'][59214]['VariableChanged']=$now-10;
$GLOBALS['egiz_variables'][59214]['VariableUpdated']=$now-10;
$pair=$extended->invoke($m,$now);
egiShareAssert(($pair['basis']??null)==='LOCAL_CARINA_TOR_ZONE_IN'&&$pair['inside']===true,
    'outer reentry cancels fallback OUT without positive HOME claim');
echo "SHADOW EgiGeoZone and Geofency strict + separate V2 receipt adapters PASS\n";
