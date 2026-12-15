<?php
namespace App\Services;

/** Sampled, fixed-size private local telemetry. No tokens, IPs, raw paths,
 * payloads or user identifiers. Nonblocking locks deliberately drop samples
 * rather than delay live gameplay on shared hosting. */
final class PerformanceMetrics {
    public const SAMPLE_EVERY=10;
    public const MINUTES=60;
    public const BUCKETS=[10,25,50,100,250,500,1000,2500,5000,10000,30000];
    private function directory(): string {return storage_path('app/private/pq-performance');}
    private function slot(int $minute): string {return $this->directory().'/'.($minute%self::MINUTES).'.json';}
    public function record(string $route,int $status,float $ms,?array $sql=null,bool $sampled=false,bool $authenticated=false,?string $version=null,?bool $cacheHit=null): void {
        if(!preg_match('~^api/v1/[A-Za-z0-9_/{}/.-]{1,120}$~D',$route))return;
        if(!$sampled&&random_int(1,self::SAMPLE_EVERY)!==1)return;
        $dir=$this->directory();
        if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))return;
        $minute=intdiv(time(),60);
        $fp=@fopen($this->slot($minute),'c+');
        if(!$fp)return;
        try {
            if(!flock($fp,LOCK_EX|LOCK_NB))return;
            $raw=stream_get_contents($fp,262144);
            $data=json_decode($raw?:'',true);
            if(!is_array($data)||($data['minute']??null)!==$minute)$data=['minute'=>$minute,'routes'=>[]];
            if(!isset($data['routes'][$route])&&count($data['routes'])>=48)$route='other';
            $row=$data['routes'][$route]??['n'=>0,'errors'=>0,'throttled'=>0,'hist'=>array_fill(0,count(self::BUCKETS)+1,0)];
            $row['n']++;$row['errors']+=(int)($status>=400);$row['throttled']+=(int)($status===429);
            $row['status_n']=($row['status_n']??0)+1;
            $row['unavailable']=($row['unavailable']??0)+(int)($status===503);
            if($sql!==null){
                $row['sql_n']=($row['sql_n']??0)+1;
                $row['sql_count']=($row['sql_count']??0)+max(0,(int)($sql['count']??0));
                $row['sql_ms']=($row['sql_ms']??0)+max(0,(float)($sql['ms']??0));
                $row['sql_slow']=($row['sql_slow']??0)+max(0,(int)($sql['slow']??0));
            }
            $row['auth_n']=($row['auth_n']??0)+(int)$authenticated;
            if($cacheHit!==null){$row['cache_n']=($row['cache_n']??0)+1;$row['cache_hits']=($row['cache_hits']??0)+(int)$cacheHit;}
            $version=is_string($version)&&preg_match('/^[0-9]{1,4}\\.[0-9]{1,4}\\.[0-9]{1,4}\\+[0-9]{1,10}$/D',$version)?$version:'unknown';
            $row['versions']=$row['versions']??[];
            if(!isset($row['versions'][$version])&&count($row['versions'])>=8)$version='other';
            $row['versions'][$version]=($row['versions'][$version]??0)+1;
            $i=0;while($i<count(self::BUCKETS)&&$ms>self::BUCKETS[$i])$i++;
            $row['hist'][$i]++;$data['routes'][$route]=$row;
            $encoded=json_encode($data,JSON_THROW_ON_ERROR);
            rewind($fp);ftruncate($fp,0);fwrite($fp,$encoded);fflush($fp);
        } finally {flock($fp,LOCK_UN);fclose($fp);}
    }
    /** Completed-minute observations; missing or contended slots remain unknown. */
    public function history(int $minutes=15): array {
        $minutes=max(1,min(self::MINUTES,$minutes));$now=intdiv(time(),60);$out=[];
        for($m=$now-$minutes;$m<$now;$m++){
            $item=['minute'=>$m,'samples'=>null,'rpm'=>null,'errors'=>null,'throttled'=>null,'unavailable'=>null,'status_samples'=>null];
            $fp=@fopen($this->slot($m),'r');
            if($fp){
                try{
                    if(flock($fp,LOCK_SH|LOCK_NB)){
                        $data=json_decode(stream_get_contents($fp,262144)?:'',true);
                        if(($data['minute']??null)===$m&&is_array($data['routes']??null)){
                            $item['samples']=0;$item['errors']=0;$item['throttled']=0;$item['status_samples']=0;$unavailable=0;
                            foreach($data['routes'] as $row){
                                $item['samples']+=(int)($row['n']??0);
                                $item['errors']+=(int)($row['errors']??0);
                                $item['throttled']+=(int)($row['throttled']??0);
                                $item['status_samples']+=(int)($row['status_n']??0);
                                $unavailable+=(int)($row['unavailable']??0);
                            }
                            $item['rpm']=$item['samples']*self::SAMPLE_EVERY;
                            if($item['status_samples']>0)$item['unavailable']=$unavailable;
                        }
                    }
                }finally{flock($fp,LOCK_UN);fclose($fp);}
            }
            $out[]=$item;
        }
        return $out;
    }
    public function report(int $minutes=15): array {
        $minutes=max(1,min(self::MINUTES,$minutes));$now=intdiv(time(),60);$rows=[];
        // Exclude the partial current minute for comparable rates.
        for($m=$now-$minutes;$m<$now;$m++){
            $fp=@fopen($this->slot($m),'r');if(!$fp)continue;
            try{
                if(!flock($fp,LOCK_SH|LOCK_NB))continue;
                $data=json_decode(stream_get_contents($fp,262144)?:'',true);
                if(($data['minute']??null)!==$m)continue;
                foreach($data['routes']??[] as $name=>$row){
                    $r=$rows[$name]??['n'=>0,'errors'=>0,'throttled'=>0,'hist'=>array_fill(0,count(self::BUCKETS)+1,0)];
                    foreach(['n','errors','throttled'] as $k)$r[$k]+=$row[$k];
                    foreach(['sql_n','sql_count','sql_ms','sql_slow'] as $k)$r[$k]=($r[$k]??0)+($row[$k]??0);
                    foreach(['auth_n','cache_n','cache_hits','status_n','unavailable'] as $k)$r[$k]=($r[$k]??0)+($row[$k]??0);
                    foreach($row['versions']??[] as $v=>$n){if(!isset($r['versions'][$v])&&count($r['versions']??[])>=16)$v='other';$r['versions'][$v]=($r['versions'][$v]??0)+$n;}
                    foreach($row['hist'] as $i=>$n)$r['hist'][$i]+=$n;
                    $rows[$name]=$r;
                }
            }finally{flock($fp,LOCK_UN);fclose($fp);}
        }
        uasort($rows,fn($a,$b)=>$b['n']<=>$a['n']);
        foreach($rows as &$row){
            $row['rpm']=round($row['n']*self::SAMPLE_EVERY/$minutes,1);
            foreach(['p50'=>.5,'p95'=>.95,'p99'=>.99] as $key=>$q){
                $sum=0;$row[$key]=null;
                if($row['n']<1)continue;
                foreach($row['hist'] as $i=>$n){
                    $sum+=$n;if($sum>=ceil($row['n']*$q)){
                        $row[$key]=self::BUCKETS[$i]??'>30000';break;
                    }
                }
            }
            $row['cache_misses']=($row['cache_n']??0)>0?max(0,$row['cache_n']-$row['cache_hits']):null;
            $row['unavailable']=($row['status_n']??0)>0?$row['unavailable']:null;
            $sqlN=$row['sql_n']??0;
            $row['sql_avg_count']=$sqlN?round($row['sql_count']/$sqlN,1):null;
            $row['sql_avg_ms']=$sqlN?round($row['sql_ms']/$sqlN,1):null;
            $row['sql_slow_samples']=$sqlN?$row['sql_slow']:null;
            unset($row['hist'],$row['sql_count'],$row['sql_ms'],$row['sql_slow']);
        }unset($row);
        return $rows;
    }
}
