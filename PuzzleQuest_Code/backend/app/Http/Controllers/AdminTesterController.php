<?php
namespace App\Http\Controllers;

use App\Services\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AdminTesterController extends Controller {
    private function owner(Request $r,bool $write=false): object {
        $admin=$r->attributes->get('admin');
        abort_unless($admin && $admin->role==='owner',403);
        if($write)abort_unless(time()-(int)$r->session()->get('admin_reauth_at',0)<=600,403,
            'Please reauthenticate as Owner before modifying testers.');
        return $admin;
    }
    public function index(Request $r){
        $this->owner($r);
        $testers=DB::table('tester_enrollments as t')
            ->join('users as u','u.id','=','t.user_id')
            ->select('t.user_id','t.state','t.start_date','u.email','u.name')
            ->orderByDesc('t.created_at')->limit(100)->get();
        $claims=DB::table('tester_weeks as w')
            ->join('users as u','u.id','=','w.user_id')
            ->whereNotNull('w.completion_code')
            ->orderByDesc('w.completed_at')->limit(100)
            ->get(['w.user_id','u.name','u.email','w.week_number',
                'w.completion_code','w.completed_at','w.feedback']);
        return view('admin.testers',['testers'=>$testers,'claims'=>$claims]);
    }
    public function enroll(Request $r,Settings $settings){
        $admin=$this->owner($r,true);
        $d=$r->validate(['email'=>'required|email:rfc|max:254']);
        $user=DB::table('users')->where('email',strtolower(trim($d['email'])))
            ->where('is_guest',false)->where('status','active')->first();
        if(!$user)return back()->withErrors(['email'=>'Registered active player not found.']);
        $existing=DB::table('tester_enrollments')->where('user_id',$user->id)->first();
        if($existing){
            DB::table('tester_enrollments')->where('user_id',$user->id)
                ->update(['state'=>'active','updated_at'=>now()]);
        }else{
            DB::table('tester_enrollments')->insert([
                'user_id'=>$user->id,'state'=>'active',
                'start_date'=>now('UTC')->toDateString(),
                'created_at'=>now(),'updated_at'=>now(),
            ]);
        }
        $settings->audit($admin->id,'tester.enroll',(string)$user->id);
        return back()->with('success','Tester enrolled. Ask them to restart the app; paid ads are disabled for testers.');
    }
    public function stop(Request $r,Settings $settings){
        $admin=$this->owner($r,true);
        $d=$r->validate(['user_id'=>'required|integer|exists:tester_enrollments,user_id']);
        DB::table('tester_enrollments')->where('user_id',$d['user_id'])
            ->update(['state'=>'disabled','updated_at'=>now()]);
        $settings->audit($admin->id,'tester.disable',(string)$d['user_id']);
        return back()->with('success','Tester disabled.');
    }
}
