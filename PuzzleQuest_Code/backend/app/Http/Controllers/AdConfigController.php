<?php
namespace App\Http\Controllers;

use App\Services\Settings;
use Illuminate\Http\JsonResponse;

final class AdConfigController extends Controller
{
    public function show(Settings $settings): JsonResponse
    {
        $value=$settings->get('banner_ads',[]);
        $flags=is_array($value)?$value:[];
        $android=(string)($flags['android_unit']??'');
        $ios=(string)($flags['ios_unit']??'');
        $valid=static fn(string $unit): bool =>
            (bool)preg_match('~^ca-app-pub-[0-9]{16}/[0-9]+$~D',$unit)
            && !str_starts_with($unit,'ca-app-pub-3940256099942544/');
        $reason=match(true) {
            !empty($flags['emergency_stop'])=>'emergency_stop',
            empty($flags['enabled'])=>'disabled_by_admin',
            !empty($flags['child_directed'])=>'child_policy',
            empty($flags['policy_approved']) || !$settings->get('legal_approved',false)
                =>'policy_not_approved',
            !$valid($android) || !$valid($ios)=>'units_not_configured',
            default=>'enabled',
        };
        return response()->json([
            'schema_version'=>1,
            'enabled'=>$reason==='enabled',
            'reason'=>$reason,
            'refresh_seconds'=>120,
            'android_unit'=>$reason==='enabled'?$android:'',
            'ios_unit'=>$reason==='enabled'?$ios:'',
        ])->header('Cache-Control','no-store, no-cache, must-revalidate, max-age=0')
          ->header('Pragma','no-cache');
    }
}
