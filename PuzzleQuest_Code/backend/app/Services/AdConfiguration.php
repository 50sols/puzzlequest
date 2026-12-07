<?php
namespace App\Services;

/**
 * Owner-editable ad delivery policy. These values are public; SSV keys and
 * publisher credentials are never included in a client config response.
 * Production serving remains OFF until an explicit go-live gate is approved.
 */
final class AdConfiguration {
    public const ANDROID_APP_ID='ca-app-pub-3218037275900725~5247785686';
    public const UNIT_FIELDS=[
        'android_banner','android_interstitial','android_rewarded',
        'ios_banner','ios_interstitial','ios_rewarded',
    ];
    public function __construct(private Settings $settings){}
    public function get(): array {
        $defaults=[
            'banner_enabled'=>true,'interstitial_enabled'=>true,'rewarded_enabled'=>true,
            'min_minutes'=>8,'min_levels'=>3,'max_30min'=>3,
            'max_session'=>3,'max_utc_day'=>6,
            'production_live'=>false,'units'=>[],
        ];
        $saved=$this->settings->get('ad_monetization',[]);
        if(!is_array($saved))$saved=[];
        $merged=array_replace($defaults,$saved);
        $merged['units']=is_array($merged['units'])?$merged['units']:[];
        return $merged;
    }
    public function client(): array {
        $c=$this->get();
        return [
            'banner_enabled'=>(bool)$c['banner_enabled'],
            'interstitial_enabled'=>(bool)$c['interstitial_enabled'],
            'rewarded_enabled'=>(bool)$c['rewarded_enabled'],
            'min_minutes'=>(int)$c['min_minutes'],
            'min_levels'=>(int)$c['min_levels'],
            'max_30min'=>(int)$c['max_30min'],
            // A QA APK always selects Google's sample units itself.
            // A production APK additionally requires its own opt-in build flag.
            'production_live'=>(bool)$c['production_live'],
            'units'=>array_intersect_key($c['units'],array_fill_keys(self::UNIT_FIELDS,true)),
        ];
    }
    public function save(array $data): array {
        $c=$this->get();
        foreach(['banner_enabled','interstitial_enabled','rewarded_enabled']as$flag)
            $c[$flag]=(bool)($data[$flag]??false);
        foreach(['min_minutes','min_levels','max_30min','max_session','max_utc_day']as$key)
            $c[$key]=(int)$data[$key];
        foreach(self::UNIT_FIELDS as$field){
            $unit=trim((string)($data[$field]??''));
            if($unit!==''&&!preg_match('~^ca-app-pub-[0-9]{16}/[0-9]{10}$~D',$unit))
                throw new \RuntimeException('Invalid AdMob ad unit for '.$field.'; use ca-app-pub-XXXXXXXXXXXXXXXX/YYYYYYYYYY, not an App ID.');
            if(str_starts_with($unit,'ca-app-pub-3940256099942544/'))
                throw new \RuntimeException('Demo ad units cannot be saved as production units.');
            $c['units'][$field]=$unit;
        }
        // Two-step release governance: accepting IDs does not activate paid ads.
        // Production is intentionally disabled until publisher acceptance.
        $c['production_live']=false;
        $this->settings->set('ad_monetization',$c);
        return $c;
    }
    /**
     * Independent owner go-live switch. Saving any changed ad settings
     * disables serving until the publisher reviews the new unit IDs again.
     * This switch is invoked only by the owner-only, reauthenticated admin form.
     */
    public function setProductionLive(bool $enabled): array {
        $c=$this->get();
        if($enabled){
            if(!$this->settings->get('legal_approved',false))
                throw new \RuntimeException('Approve and publish the legal/privacy policy before enabling paid ads.');
            $missing=[];$active=0;
            foreach(['banner','interstitial','rewarded'] as $format){
                if(empty($c[$format.'_enabled']))continue;
                $active++;
                $unit=$c['units']['android_'.$format]??'';
                if(!is_string($unit)||!preg_match('~^ca-app-pub-3218037275900725/[0-9]{10}$~D',$unit))
                    $missing[]='android_'.$format;
            }
            if($active===0)throw new \RuntimeException('Enable at least one real Android advertising format.');
            if($missing)throw new \RuntimeException('Missing or invalid production AdMob units: '.implode(', ',$missing));
        }
        $c['production_live']=$enabled;
        $this->settings->set('ad_monetization',$c);
        return $c;
    }
    public function unit(string $platform,string $format): ?string {
        $c=$this->get();
        $unit=$c['units'][$platform.'_'.$format]??null;
        return is_string($unit)&&preg_match('~^ca-app-pub-3218037275900725/[0-9]{10}$~D',$unit)?$unit:null;
    }
}
