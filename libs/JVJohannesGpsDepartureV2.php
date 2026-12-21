<?php
declare(strict_types=1);

/**
 * Display-only independent departure observation from the existing personal
 * Xiaomi/Hilux GPS log. The gate's status can qualify a LOCAL reference,
 * not a person, direction, motor command or arrival. Raw coordinates and
 * the reference are never returned in the report. No historical replay.
 */
final class JVJohannesGpsDepartureV2
{
    public const SOURCE = 'JGPS:25009:23660:30894:18696';
    public const PHONE_KEY = 'JPHONE:35965:50000:41869:28055';
    private const MAX_RAW = 100000;
    private const MAX_ROWS = 300;
    private const MAX_ACCURACY = 60.0;
    private const LIVE_WINDOW = 120;
    private const RETURN_GRACE = 300;

    private static function timeOK(mixed $v,int $now):bool
    {
        return is_int($v)&&$v>0&&$v<=$now+5;
    }
    private static function dateAt(string $value):?int
    {
        $d=DateTimeImmutable::createFromFormat('!d.m.Y H:i:s',$value);
        return $d instanceof DateTimeImmutable&&$d->format('d.m.Y H:i:s')===$value?$d->getTimestamp():null;
    }
    private static function num(mixed $x):bool
    {
        return (is_int($x)||is_float($x))&&is_finite((float)$x);
    }
    private static function pointOK(array $p):bool
    {
        return self::num($p['lat']??null)&&self::num($p['lon']??null)
            &&abs($p['lat'])<=90&&abs($p['lon'])<=180
            &&(!($p['lat']==0&&$p['lon']==0));
    }
    private static function distance(array $a,array $b):float
    {
        $dy=deg2rad($b['lat']-$a['lat']);$dx=deg2rad($b['lon']-$a['lon']);
        $h=sin($dy/2)**2+cos(deg2rad($a['lat']))*cos(deg2rad($b['lat']))*sin($dx/2)**2;
        return 6371000.0*2*asin(sqrt(max(0,min(1,$h))));
    }

    /** Strict original seven-column text protocol, actual receipt and GPS time. */
    private static function parse(string $raw,int $now):?array
    {
        if(strlen($raw)>self::MAX_RAW||strlen($raw)<100)return null;
        $lines=preg_split('/\R/',trim($raw));
        if(!is_array($lines)||count($lines)<3||count($lines)>self::MAX_ROWS+3
            ||trim($lines[0])!=='SCHIEBETOR GPS - FAHRPROTOKOLL'
            ||preg_replace('/\s+/','',trim($lines[1]))!=='Empfangszeit|GPS-Zeit|Breitengrad|Laengengrad|Genauigkeit(m)|Tempo(km/h)|Kurs(Grad)')
            return null;
        $rows=[];$last=null;
        foreach(array_slice($lines,2) as $line) {
            if(trim($line)==='')continue;
            $v=array_map('trim',explode('|',$line));
            if(count($v)!==7||!preg_match('/^\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}:\d{2}$/D',$v[0])
                ||!preg_match('/^\d{2}:\d{2}:\d{2}$/D',$v[1])
                ||!preg_match('/^-?\d{1,3}\.\d{1,10}$/D',$v[2])
                ||!preg_match('/^-?\d{1,3}\.\d{1,10}$/D',$v[3])
                ||!preg_match('/^(?:-|\d{1,4}(?:\.\d{1,5})?)$/D',$v[4])
                ||!preg_match('/^(?:-|\d{1,4}(?:\.\d{1,5})?)$/D',$v[5])
                ||!preg_match('/^(?:-|\d{1,3}(?:\.\d{1,5})?)$/D',$v[6]))return null;
            $receipt=self::dateAt($v[0]);
            if(!self::timeOK($receipt,$now)||($last!==null&&$receipt<=$last))return null;
            $fix=self::dateAt(substr($v[0],0,10).' '.$v[1]);
            // Midnight: a receipt shortly after midnight may have a preceding-day fix.
            if($fix!==null&&$fix>$receipt+5&&$fix-$receipt>23*3600)
                $fix=self::dateAt(date('d.m.Y',strtotime('-1 day',$receipt)).' '.$v[1]);
            $p=['at'=>$receipt,'fix'=>$fix,'lat'=>(float)$v[2],'lon'=>(float)$v[3],
                'acc'=>$v[4]==='-'?null:(float)$v[4],'speed'=>$v[5]==='-'?null:(float)$v[5]];
            if(!self::pointOK($p))return null;
            $rows[]=$p;$last=$receipt;
        }
        return count($rows)>0?$rows:null;
    }

    private static function quality(array $p):bool
    {
        return self::num($p['acc']??null)&&$p['acc']>0&&$p['acc']<=self::MAX_ACCURACY
            &&is_int($p['fix']??null)&&$p['at']-$p['fix']>=-2&&$p['at']-$p['fix']<=20;
    }

    private static function verifiedAnchor(mixed $a,int $now):bool
    {
        return is_array($a)&&self::pointOK($a)&&self::timeOK($a['at']??null,$now)
            &&self::num($a['uncertainty']??null)&&$a['uncertainty']>0&&$a['uncertainty']<=110;
    }

    /**
     * Match the existing gate diagnostic's actual OnChange receipt to the
     * exact raw row. A short stationary cluster checks the local reference.
     * Its reported distance + GPS accuracy + margin are deducted from every
     * radial test. An old diagnostic can seed geometry, never an old OUT.
     */
    private static function findAnchor(array $rows,string $status,int $now):?array
    {
        if(strlen($status)>50000||!str_starts_with(trim($status),'SCHIEBETOR v1.6.2-SHADOW'))return null;
        if(!preg_match('/Letzter GPS-OnChange-Check \(bleibt nach Timer erhalten\):\s*(\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}:\d{2})\s*\|\s*Grund:\s*[A-Z0-9_]+\s*\|\s*Abstand:\s*(\d{1,3}(?:\.\d+)?)\s*m\s*\|\s*Fortschritt:\s*[-+]?\d+(?:\.\d+)?\s*m\s*\|\s*Genauigkeit:\s*(\d{1,3}(?:\.\d+)?)\s*m/',$status,$m))return null;
        $at=self::dateAt($m[1]);$dist=(float)$m[2];$acc=(float)$m[3];
        if(!self::timeOK($at,$now)||$dist>50||$acc<=0||$acc>50||$dist+$acc+10>110)return null;
        foreach($rows as $i=>$p) {
            if($p['at']!==$at||!self::quality($p)||abs($p['acc']-$acc)>0.2
                ||$p['speed']===null||$p['speed']>5.0)continue;
            $good=0;$first=$at;
            for($j=$i;$j>=0&&$at-$rows[$j]['at']<=65;$j--){
                $q=$rows[$j];
                if(!self::quality($q)||$q['speed']===null||$q['speed']>5.0
                    ||self::distance($p,$q)>50)continue;
                $good++;$first=$q['at'];
            }
            if($good>=3&&$at-$first>=15) return ['lat'=>$p['lat'],'lon'=>$p['lon'],
                'at'=>$at,'uncertainty'=>$dist+$acc+10.0];
        }
        return null;
    }

    private static function triple(array $p,array $q,array $r):bool
    {
        if(!self::quality($p)||!self::quality($q)||!self::quality($r))return false;
        $a=$q['at']-$p['at'];$b=$r['at']-$q['at'];
        if($a<3||$a>35||$b<3||$b>35||$r['at']-$p['at']<10
            ||$q['fix']<=$p['fix']||$r['fix']<=$q['fix'])return false;
        return self::distance($p,$q)<=45*$a+$p['acc']+$q['acc']
            &&self::distance($q,$r)<=45*$b+$q['acc']+$r['acc'];
    }

    /** Three successive, live, uncertainty-discounted outbound fixes. */
    private static function departure(array $p,array $q,array $r,array $a):bool
    {
        if(!self::triple($p,$q,$r))return false;
        $d1=self::distance($a,$p);$d2=self::distance($a,$q);$d3=self::distance($a,$r);
        $u=$a['uncertainty'];
        return $d1<=260&&$d1-$p['acc']-$u<180
            &&$d2-$q['acc']-$u>=160&&$d3-$r['acc']-$u>=250
            &&$d2-$d1>=35&&$d3-$d2>=35
            &&$d3-$d1-$p['acc']-$r['acc']>=80;
    }

    /** Stationary near the qualified reference; not HOME. */
    private static function near(array $p,array $q,array $r,array $a):bool
    {
        if(!self::triple($p,$q,$r)||$r['at']-$p['at']<15)return false;
        foreach([$p,$q,$r] as $x)
            if($x['speed']===null||$x['speed']>5.0
                ||self::distance($a,$x)+$x['acc']+$a['uncertainty']>160)return false;
        return self::distance($p,$q)<=35&&self::distance($q,$r)<=35;
    }

    /**
     * Only the local attribute contains a reference. report/receipt are
     * coordinate-free. Positive WiFi or real HOME-IN supersedes this OUT.
     */
    public static function evaluate(string $raw,string $status,array $old,int $now,?int $positiveAt,?int $homeInAt):array
    {
        $report=['authority'=>'JOHANNES_GPS_DEPARTURE_DISPLAY_ONLY','sourceKey'=>self::SOURCE,
            'referenceQualified'=>false,'status'=>'SOURCE_UNAVAILABLE','outAt'=>null,
            'nearSince'=>null,'lastReceiptAt'=>null,'mayControlGate'=>false,'personCertified'=>false];
        $empty=['schema'=>1,'sourceKey'=>self::SOURCE,'anchor'=>null,'rawDigest'=>null,
            'diagnosticDigest'=>null,'watermark'=>null,'outAt'=>null,'nearSince'=>null,'returnAt'=>null];
        $prior=($old['schema']??null)===1&&($old['sourceKey']??null)===self::SOURCE;
        $s=$empty;
        if($prior) {
            if(self::verifiedAnchor($old['anchor']??null,$now))$s['anchor']=$old['anchor'];
            foreach(['rawDigest','diagnosticDigest'] as $k)
                if(is_string($old[$k]??null)&&preg_match('/^[a-f0-9]{64}$/D',$old[$k]))$s[$k]=$old[$k];
            foreach(['watermark','outAt','nearSince','returnAt'] as $k)
                if(self::timeOK($old[$k]??null,$now))$s[$k]=$old[$k];
            if(is_int($old['watermark']??null)&&$old['watermark']>$now+5)
                return ['next'=>$old,'receipt'=>[],'report'=>$report];
        }
        if($s['anchor']===null) {$s['outAt']=null;$s['nearSince']=null;$s['returnAt']=null;}
        if($s['outAt']!==null&&($s['watermark']===null||$s['outAt']>$s['watermark']))$s['outAt']=null;
        if($s['outAt']===null||($s['nearSince']!==null&&$s['nearSince']<=$s['outAt']))$s['nearSince']=null;
        $positive=max(self::timeOK($positiveAt,$now)?$positiveAt:0,self::timeOK($homeInAt,$now)?$homeInAt:0);
        if($positive>0&&$s['outAt']!==null&&$positive>$s['outAt']){
            $s['returnAt']=max($s['returnAt']??0,$positive);$s['outAt']=null;$s['nearSince']=null;
        }
        if($raw===''||strlen($raw)>self::MAX_RAW||$status===''||strlen($status)>50000
            ||!str_starts_with(trim($status),'SCHIEBETOR v1.6.2-SHADOW'))
            return ['next'=>$s,'receipt'=>[],'report'=>$report];
        $rd=hash('sha256',$raw);$sd=hash('sha256',$status);
        $changed=$rd!==$s['rawDigest'];$changedStatus=$sd!==$s['diagnosticDigest'];
        if($changed||($s['anchor']===null&&$changedStatus)){
            $rows=self::parse($raw,$now);
            if($rows===null)return ['next'=>$s,'receipt'=>[],'report'=>$report];
            $latest=$rows[count($rows)-1]['at'];
            if($s['watermark']!==null&&$latest<$s['watermark'])
                return ['next'=>$s,'receipt'=>[],'report'=>$report];
            if($s['anchor']===null)$s['anchor']=self::findAnchor($rows,$status,$now);
            $floor=$s['watermark']??0;
            if($s['anchor']!==null&&$changed) {
                for($i=2;$i<count($rows);$i++){
                    $r=$rows[$i];$at=$r['at'];
                    if($at<=$floor||$now-$at>self::LIVE_WINDOW)continue;
                    $p=$rows[$i-2];$q=$rows[$i-1];
                    if($now-$p['at']>self::LIVE_WINDOW+70)continue;
                    if(self::departure($p,$q,$r,$s['anchor'])&&$at>max($positive,$s['returnAt']??0)){
                        if($s['outAt']===null)$s['outAt']=$at;
                        $s['nearSince']=null;
                    } elseif($s['outAt']!==null&&$at>$s['outAt']&&self::near($p,$q,$r,$s['anchor'])
                        &&$s['nearSince']===null) $s['nearSince']=$at;
                }
            }
            $s['watermark']=$latest;$s['rawDigest']=$rd;
        }
        $s['diagnosticDigest']=$s['anchor']===null?$sd:null;
        if($s['nearSince']!==null&&$now-$s['nearSince']>=self::RETURN_GRACE){
            $s['returnAt']=max($s['returnAt']??0,$s['nearSince']);
            $s['outAt']=null;$s['nearSince']=null;
        }
        $report['referenceQualified']=$s['anchor']!==null;
        $report['referenceUncertaintyM']=$s['anchor']!==null?(int)ceil($s['anchor']['uncertainty']):null;
        $report['outAt']=$s['outAt'];$report['nearSince']=$s['nearSince'];$report['lastReceiptAt']=$s['watermark'];
        $report['status']=$s['anchor']===null?'REFERENCE_WAITING':($s['outAt']!==null
            ?($s['nearSince']!==null?'OUT_NEAR_RETURN_PENDING':'OUT_QUALIFIED')
            :($s['returnAt']!==null?'RETURN_UNCONFIRMED':'WAITING_FOR_LIVE_OUT'));
        $receipt=[];
        if($s['anchor']!==null){
            if($s['outAt']!==null)
                $receipt=['verified'=>true,'key'=>self::PHONE_KEY,'inside'=>false,'at'=>$s['outAt'],
                    'basis'=>'LOCAL_JOHANNES_GPS_OUT','gpsKey'=>self::SOURCE];
            elseif($s['returnAt']!==null)
                $receipt=['verified'=>true,'key'=>self::PHONE_KEY,'inside'=>true,'at'=>$s['returnAt'],
                    'basis'=>'LOCAL_JOHANNES_GPS_RETURN_UNCONFIRMED','gpsKey'=>self::SOURCE];
        }
        return ['next'=>$s,'receipt'=>$receipt,'report'=>$report];
    }
}
