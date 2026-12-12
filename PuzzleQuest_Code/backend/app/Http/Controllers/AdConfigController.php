<?php
namespace App\Http\Controllers;

use App\Services\{Settings,AdConfiguration};
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AdConfigController extends Controller
{
    public function show(Request $request, Settings $settings, AdConfiguration $config): JsonResponse
    {
        // Only PUBLIC ad policy/IDs are sent. Never return provider credentials.
        // The installed 1.2.3 Android banner expects the legacy schema;
        // the current Flutter ad/reward policy expects production_live and units.
        $policy=$config->client();
        // The config endpoint is intentionally public, but a valid bearer token
        // can identify invited ad-free testers, including clients on older APIs.
        $token=$request->bearerToken();
        if(is_string($token) && $token!=='' && strlen($token)<=256){
            $uid=DB::table('api_tokens')->where('token_hash',hash('sha256',$token))
                ->where('expires_at','>',now())->value('user_id');
            if($uid && app(\App\Services\TesterProgram::class)->isEnrolled((int)$uid)){
                return response()->json(array_merge($policy,[
                    'banner_enabled'=>false,'interstitial_enabled'=>false,
                    'rewarded_enabled'=>false,'production_live'=>false,
                    'units'=>[],'schema_version'=>1,'enabled'=>false,
                    'reason'=>'tester_ads_disabled','refresh_seconds'=>120,
                    'android_unit'=>'','ios_unit'=>'',
                ]))->header('Cache-Control','private, no-store, max-age=0');
            }
        }
        $flags=$settings->get('banner_ads',[]);
        $flags=is_array($flags)?$flags:[];
        $android=(string)($policy['units']['android_banner']??'');
        $ios=(string)($policy['units']['ios_banner']??'');
        $valid=static fn(string $unit): bool =>
            (bool)preg_match('~^ca-app-pub-3218037275900725/[0-9]{10}$~D',$unit);

        $reason=match(true) {
            !empty($flags['emergency_stop'])=>'emergency_stop',
            !empty($flags['child_directed'])=>'child_policy',
            !$policy['banner_enabled'] || empty($flags['enabled'])=>'disabled_by_admin',
            empty($flags['policy_approved']) || !$settings->get('legal_approved',false)
                =>'policy_not_approved',
            !$policy['production_live']=>'production_not_live',
            !$valid($android)=>'units_not_configured',
            $ios!==''&&!$valid($ios)=>'units_not_configured',
            default=>'enabled',
        };
        $enabled=$reason==='enabled';
        return response()->json(array_merge($policy,[
            'schema_version'=>1,
            'enabled'=>$enabled,
            'reason'=>$reason,
            'refresh_seconds'=>120,
            'android_unit'=>$enabled?$android:'',
            'ios_unit'=>$enabled?$ios:'',
        ]))->header('Cache-Control','no-store, no-cache, must-revalidate, max-age=0')
          ->header('Pragma','no-cache');
    }
}
