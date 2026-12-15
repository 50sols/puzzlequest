<?php
namespace App\Http\Controllers;
use App\Services\{Settings,Content,Backups,Updates,Notifications,AdConfiguration,WorldNotificationImage,AppAdsTxt};
use App\Support\Json;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Hash,Storage};
use Illuminate\Support\Str;
final class AdminController extends Controller {
    public const MODULES=[1=>'نظرة عامة',2=>'العوالم والمراحل',3=>'نشر أصول المراحل',4=>'المتجر والاقتصاد',5=>'المكافآت اليومية',6=>'اللاعبون والتقدم',7=>'مباني القرية',8=>'المهام والمجموعات',9=>'الإعلانات والتحقق',10=>'الخصوصية والدعم',11=>'تحديثات النظام والنسخ',12=>'الإشعارات والجدولة',13=>'إعدادات النظام',14=>'ساحة تحدي الأصدقاء'];
    public function __construct(private Settings $settings){}
    public function login(){return view('admin.login');}
    public function authenticate(Request $r){$d=$r->validate(['email'=>'required|email:rfc','password'=>'required|string|max:256']);$a=DB::table('admins')->where('email',strtolower($d['email']))->where('active',true)->first();if(!$a||!Hash::check($d['password'],$a->password)||(app()->isDownForMaintenance()&&$a->role!=='owner'))return back()->withErrors(['login'=>'بيانات الدخول غير صحيحة'])->onlyInput('email');$r->session()->regenerate();$r->session()->put(['admin_id'=>$a->id,'admin_reauth_at'=>time()]);$this->settings->audit($a->id,'admin.login');return redirect(app()->isDownForMaintenance()?'/admin/system-update-status':'/admin');}
    public function logout(Request $r){$r->session()->invalidate();$r->session()->regenerateToken();return redirect('/admin/login');}
    public function reauth(Request $r){$r->validate(['password'=>'required|string|max:256']);if(!Hash::check($r->input('password'),$r->attributes->get('admin')->password))return back()->withErrors(['reauth'=>'كلمة المرور غير صحيحة']);$r->session()->put('admin_reauth_at',time());return back()->with('success','تم تأكيد هويتك لمدة عشر دقائق.');}
    private function allow(Request $r,int $module,bool $write=false): void {abort_unless(isset(self::MODULES[$module]),404);$role=$r->attributes->get('admin')->role;if($role==='owner')return;$allowed=match($role){'content'=>[1,2,3,8,12],'support'=>[1,6,10],'analyst'=>[1,4,5,7,8,9],default=>[]};abort_unless(in_array($module,$allowed,true),403);if($write)abort_unless(($role==='content'&&in_array($module,[2,3,8,12],true))||($role==='support'&&$module===10),403);}
    public function page(Request $r,int $module=1){$this->allow($r,$module);$data=[];$selected=$r->query('id');$q=$r->query('q','');$q=is_string($q)?mb_substr(trim($q),0,100):'';
        switch($module){
            case 1:$data['metrics']=['players'=>DB::table('users')->where('is_guest',false)->count(),'guests'=>DB::table('users')->where('is_guest',true)->where('status','active')->count(),'completed_attempts'=>DB::table('attempts')->where('state','completed')->count(),'published_levels'=>DB::table('levels')->where('published',true)->count(),'queued_jobs'=>DB::table('jobs')->count(),'failed_jobs'=>DB::table('failed_jobs')->count()];$data['records']=DB::table('audits')->orderByDesc('id')->limit(15)->get(['action','subject','created_at']);break;
            case 2:$data['records']=DB::table('levels')->orderBy('world_id')->orderBy('position')->orderBy('id')->cursorPaginate(50,['id','display_code','world_id','position','published','active_revision_id'])->withQueryString();$data['worlds']=DB::table('worlds')->orderBy('position')->get();break;
            case 3:$data['studio_counts']=['published_studio_documents'=>DB::table('studio_documents')->where('state','published')->count(),'drafts'=>DB::table('studio_documents')->where('state','draft')->count(),'artwork_files'=>DB::table('studio_media')->count()];$data['records']=DB::table('content_revisions')->orderByDesc('created_at')->orderByDesc('id')->simplePaginate(50,['id','level_id','revision','state','published_at'])->withQueryString();break;
            case 4:$data['offers']=config('puzzlequest.rules.store.offers');$data['records']=DB::table('ledger')->orderByDesc('created_at')->orderByDesc('id')->simplePaginate(50,['user_id','reference','delta','created_at'])->withQueryString();break;
            case 5:$data['records']=collect(config('puzzlequest.rules.daily_reward.days'))->map(fn($x)=>(object)$x);break;
            case 6:$users=DB::table('users')->select('id','name','email','is_guest','status','visibility','email_verified_at','created_at');if($q)$users->where(fn($w)=>$w->where('email','like','%'.$q.'%')->orWhere('name','like','%'.$q.'%'));$data['records']=$users->orderByDesc('id')->cursorPaginate(50)->withQueryString();if($selected)$data['ledger']=DB::table('ledger')->where('user_id',$selected)->orderByDesc('created_at')->limit(50)->get();break;
            case 7:$data['buildings']=config('puzzlequest.rules.village.buildings');$data['records']=DB::table('player_buildings')->orderByDesc('updated_at')->orderBy('user_id')->orderBy('building_id')->simplePaginate(50)->withQueryString();break;
            case 8:$data['missions']=config('puzzlequest.rules.missions');$data['badges']=config('puzzlequest.rules.achievements.entries');$data['records']=DB::table('claims')->where('type','achievement')->orderByDesc('id')->simplePaginate(50,['user_id','reference','created_at'])->withQueryString();break;
            case 9:$data['banner_config']=$this->settings->get('banner_ads',[]);$data['policy']=config('puzzlequest.rules.advertising');$data['ad_configuration']=app(AdConfiguration::class)->get();$data['ad_android_app_id']=AdConfiguration::ANDROID_APP_ID;$data['app_ads_txt']=app(AppAdsTxt::class)->content();$data['records']=DB::table('reward_requests')->orderByDesc('created_at')->orderByDesc('id')->simplePaginate(50,['id','user_id','type','state','created_at','updated_at'])->withQueryString();break;
            case 10:$data['records']=DB::table('support_tickets')->orderByDesc('updated_at')->orderByDesc('id')->simplePaginate(50,['id','user_id','category','title','state','created_at'])->withQueryString();if($selected){$data['ticket']=DB::table('support_tickets')->where('id',$selected)->first();$data['replies']=DB::table('support_replies')->where('ticket_id',$selected)->orderBy('id')->simplePaginate(50,['*'],'reply_page')->withQueryString();}break;
            case 11:$data['records']=DB::table('system_releases')->orderByDesc('created_at')->limit(30)->get(['id','version','state','backup_path','created_at']);$data['version']=app(Updates::class)->version();$data['backup_inventory']=app(Backups::class)->retentionInventory();$data['backups']=collect($data['backup_inventory']['entries'])->pluck('path')->take(30)->values();break;
            case 12:$data['records']=DB::table('push_campaigns')->orderByDesc('created_at')->orderByDesc('id')->simplePaginate(50,['id','category','state','local_wall_time','expires_at','created_at'])->withQueryString();$data['deliveries']=DB::table('push_deliveries')->orderByDesc('updated_at')->limit(40)->get(['campaign_id','user_id','timezone','original_due_at','due_at','state','reason']);
                if($r->attributes->get('admin')->role==='owner'){
                    $search=mb_substr(trim((string)$r->query('user_q','')),0,100);
                    // Discovery lists ALL active players; delivery requires explicit opt-in and an active device.
                    $users=DB::table('users')->where('status','active');
                    if($search!==''){
                        $users->where(function($query)use($search){
                            $query->where('name','like','%'.$search.'%')
                                ->orWhere('email','like','%'.$search.'%');
                            if(ctype_digit($search))$query->orWhere('id',(int)$search);
                        });
                    }
                    $found=$users->orderByDesc('id')->limit(150)->get(['id','name','email','is_guest','preferences']);
                    $permitted=DB::table('push_devices')->whereIn('user_id',$found->pluck('id'))
                        ->where('active',true)->where('permission',true)->distinct()->pluck('user_id')->all();
                    $deviceIds=array_fill_keys($permitted,true);
                    $data['push_test_users']=$found->map(function($user)use($deviceIds){
                        $user->push_ready=(Json::read($user->preferences?:'{}')['push']??false)===true
                            &&isset($deviceIds[$user->id]);
                        $user->push_status=$user->push_ready?'جاهز للإرسال':
                            (isset($deviceIds[$user->id])?'لم يوافق على الإشعارات':'لا يوجد جهاز Push مسجل');
                        if($user->is_guest)$user->email=null;
                        unset($user->preferences);
                        return $user;
                    });
                    $data['push_test_ready']=$data['push_test_users']->where('push_ready',true)->count();
                    $data['push_test_query']=$search;
                    // Owner-visible transport diagnostics: no FCM token or
                    // Google service account secrets are recorded or rendered.
                    $data['push_test_history']=DB::table('audits')
                        ->where('action','admin.push_test')->orderByDesc('created_at')
                        ->limit(8)->get(['subject','metadata','created_at'])
                        ->map(function($item){
                            $item->details=Json::read($item->metadata?:'{}');
                            unset($item->metadata);
                            return $item;
                        });
                }
                break;
            case 14:
                $data['arena_metrics']=[
                    'friendships'=>DB::table('friendships')->count(),
                    'pending_requests'=>DB::table('friend_requests')->where('state','pending')->count(),
                    'online_players'=>DB::table('player_presence')->where('invisible',false)
                        ->where('last_seen_at','>=',now()->subSeconds(90))->count(),
                    'pending_challenges'=>DB::table('friend_challenges')->where('state','pending')->count(),
                    'accepted_challenges'=>DB::table('friend_challenges')->where('state','accepted')->count(),
                    'completed_challenges'=>DB::table('friend_challenges')->where('state','completed')->count(),
                ];
                $data['arena_enabled']=$this->settings->get('friends_arena_enabled',true);
                $data['records']=DB::table('friend_challenges')
                    ->orderByDesc('created_at')->orderByDesc('id')
                    ->simplePaginate(50,['id','creator_id','opponent_id','level_id','mode','state','winner_id','created_at'])->withQueryString();
                break;
            case 13:$data['tab']=$r->query('tab','general');$data['settings']=DB::table('settings')->get(['key','secret','updated_at']);$data['legal']=DB::table('legal_documents')->get();$data['admins']=DB::table('admins')->get(['id','name','email','role','active']);$data['runtime']=['version'=>app(Updates::class)->version(),'PHP'=>PHP_VERSION,'Laravel'=>app()->version(),'domain'=>config('app.url'),'Firebase'=>config('puzzlequest.firebase_project'),'Google Audience'=>config('puzzlequest.google_client_id')];break;
        }
        $forms=config('admin_forms.'.$module,[]);
        if($module===12){
            $data['promotion_worlds']=app(WorldNotificationImage::class)->available();
            foreach($forms as &$form){
                if($form['action']!=='campaign')continue;
                foreach($form['fields'] as &$field){
                    if($field['name']==='world_id')
                        $field['options']=array_merge([['value'=>'','label'=>'بدون صورة عالم']],
                            array_map(fn($w)=>['value'=>$w['id'],
                                'label'=>$w['title']['ar'].' / '.$w['title']['en']],
                                $data['promotion_worlds']));
                }unset($field);
            }unset($form);
        }
        if($module===2&&!empty($forms[0]['fields'][0]))$forms[0]['fields'][0]['options']=$data['worlds']->pluck('id')->all();
        return view('admin.module',['module'=>$module,'title'=>self::MODULES[$module],'modules'=>self::MODULES,'admin'=>$r->attributes->get('admin'),'data'=>$data,'forms'=>$forms]);
    }
    public function action(Request $r,int $module){$this->allow($r,$module,true);$admin=$r->attributes->get('admin');$action=$r->string('action')->toString();if(in_array($module,[4,5,6,7,9,11,13,14],true)&&time()-(int)$r->session()->get('admin_reauth_at',0)>600)return back()->withErrors(['reauth'=>'أكد كلمة المرور أولًا؛ انتهت صلاحية التأكيد.']);
        try{$subject=null;$result=[];switch($action){
            case 'world':abort_unless($module===2,403);$d=$r->validate(['id'=>'required|exists:worlds,id','published'=>'required|boolean']);if($d['published']&&!DB::table('levels')->where('world_id',$d['id'])->where('published',true)->exists())throw new \RuntimeException('لا يمكن نشر عالم بلا مراحل حقيقية منشورة.');DB::table('worlds')->where('id',$d['id'])->update(['published'=>$d['published'],'updated_at'=>now()]);$subject=$d['id'];break;
            case 'level_unpublish':abort_unless($module===2,403);$d=$r->validate(['id'=>'required|exists:levels,id']);DB::table('levels')->where('id',$d['id'])->update(['published'=>false,'updated_at'=>now()]);$subject=$d['id'];break;
            case 'content_upload':abort_unless($module===3,403);$r->validate(['archive'=>'required|file|max:131072']);$result=app(Content::class)->import($r->file('archive')->getRealPath());$subject=$result['id'];break;
            case 'content_publish':abort_unless($module===3,403);$d=$r->validate(['id'=>'required|uuid','device_qa'=>'required|accepted']);DB::transaction(fn()=>app(Content::class)->publish($d['id'],true));$subject=$d['id'];break;
            case 'offer_price':abort_unless($module===4,403);$d=$r->validate(['id'=>'required|in:hint_pack,shuffle_pack,full_image,starter_pack','price'=>'required|integer|between:1,1000000']);$values=$this->settings->get('offer_prices',[]);$values[$d['id']]=$d['price'];$this->settings->set('offer_prices',$values);$subject=$d['id'];break;
            case 'daily_reward':abort_unless($module===5,403);$d=$r->validate(['day'=>'required|integer|between:1,7','coins'=>'required|integer|between:0,1000000','hints'=>'required|integer|between:0,100']);$values=$this->settings->get('daily_rewards',config('puzzlequest.rules.daily_reward.days'));$values[$d['day']-1]=$d;$this->settings->set('daily_rewards',$values);break;
            case 'player_status':abort_unless($module===6&&$admin->role==='owner',403);$d=$r->validate(['id'=>'required|integer|exists:users,id','status'=>'required|in:active,suspended']);DB::transaction(function()use($d){$u=DB::table('users')->where('id',$d['id'])->lockForUpdate()->first();if(!in_array($u->status,['active','suspended'],true))throw new \RuntimeException('حالة الحساب لا تسمح بالتعديل.');DB::table('users')->where('id',$d['id'])->update(['status'=>$d['status'],'updated_at'=>now()]);if($d['status']==='suspended'){DB::table('api_tokens')->where('user_id',$d['id'])->delete();DB::table('push_devices')->where('user_id',$d['id'])->update(['active'=>false]);}});$subject=(string)$d['id'];break;
            case 'building_price':abort_unless($module===7,403);$d=$r->validate(['building'=>'required|in:cottage,windmill','stage'=>'required|integer|between:1,4','price'=>'required|integer|between:1,1000000']);$values=$this->settings->get('building_prices',[]);$values[$d['building'].':'.$d['stage']]=$d['price'];$this->settings->set('building_prices',$values);$subject=$d['building'];break;
            case 'banner_ads':
                abort_unless($module===9&&$admin->role==='owner',403);
                $d=$r->validate([
                    'enabled'=>'required|boolean',
                    'emergency_stop'=>'required|boolean',
                    'policy_approved'=>'required|boolean',
                    'child_directed'=>'required|boolean',
                ]);
                // Ad unit IDs belong to the main typed AdMob form. Preserve
                // previously stored metadata on each banner safety-policy save.
                $previous=$this->settings->get('banner_ads',[]);
                if(!is_array($previous))$previous=[];
                $this->settings->set('banner_ads',array_replace($previous,[
                    'enabled'=>(bool)$d['enabled'],
                    'emergency_stop'=>(bool)$d['emergency_stop'],
                    'policy_approved'=>(bool)$d['policy_approved'],
                    'child_directed'=>(bool)$d['child_directed'],
                ]));
                app(AdConfiguration::class)->setProductionLive(false);
                $subject='banner-policy';
                $result=['configured'=>true,'publisher_reapproval_required'=>true];
                break;
            case 'ad_live':
                abort_unless($module===9&&$admin->role==='owner',403);
                $d=$r->validate(['live'=>'required|boolean','confirm'=>'accepted']);
                $turnOn=(bool)$d['live'];
                if($turnOn){
                    if($r->input('privacy_confirmed')!=='1'||$r->input('ssv_confirmed')!=='1')
                        throw new \RuntimeException('Publisher approval requires verified privacy consent and Google AdMob SSV acceptance.');
                }
                $state=app(AdConfiguration::class)->setProductionLive($turnOn);
                $subject='paid-ads-production';
                $result=['production_live'=>$state['production_live']];
                break;
            case 'ad_policy':abort_unless($module===9&&$admin->role==='owner',403);
                $rules=[
                    'banner_enabled'=>'sometimes|boolean','interstitial_enabled'=>'sometimes|boolean','rewarded_enabled'=>'sometimes|boolean',
                    'min_minutes'=>'required|integer|between:6,60',
                    'min_levels'=>'required|integer|between:2,20',
                    'max_30min'=>'required|integer|between:1,4',
                    'max_session'=>'required|integer|between:1,10',
                    'max_utc_day'=>'required|integer|between:1,24',
                ];
                foreach(AdConfiguration::UNIT_FIELDS as$field)$rules[$field]='nullable|string|max:80';
                $d=$r->validate($rules);
                $result=['saved'=>true,'production_live'=>false];
                app(AdConfiguration::class)->save($d);
                $subject='ads-policy';break;
            case 'app_ads_txt':
                abort_unless($module===9&&$admin->role==='owner',403);
                $d=$r->validate(['app_ads_txt'=>'required|string|max:8192']);
                $this->settings->set('app_ads_txt',AppAdsTxt::normalize($d['app_ads_txt']));
                $subject='app-ads.txt';
                $result=['published'=>true,'path'=>'/app-ads.txt'];
                break;
            case 'ad_units':abort_unless($module===9&&$admin->role==='owner',403);
                throw new \RuntimeException('استخدم إعدادات وحدات AdMob الجديدة أدناه؛ لا يُقبل تنسيق الأرقام القديم.');
            case 'support_reply':abort_unless($module===10,403);$d=$r->validate(['id'=>'required|uuid|exists:support_tickets,id','body'=>'required|string|min:1|max:10000','state'=>'required|in:open,in_progress,waiting_for_player,resolved,closed']);DB::transaction(function()use($d,$admin){$t=DB::table('support_tickets')->where('id',$d['id'])->lockForUpdate()->first();DB::table('support_replies')->insert(['ticket_id'=>$t->id,'admin_id'=>$admin->id,'body'=>$d['body'],'created_at'=>now()]);DB::table('support_tickets')->where('id',$t->id)->update(['state'=>$d['state'],'updated_at'=>now()]);app(Notifications::class)->inbox($t->user_id,'support:'.Str::uuid(),'support',['ar'=>'رد على طلب الدعم','en'=>'Support reply'],['ar'=>'يوجد رد جديد على طلب المساعدة.','en'=>'There is a new reply to your support request.'],['screen'=>'help_support','ticket_id'=>$t->id]);});$subject=$d['id'];break;
            case 'backup':abort_unless($module===11,403);$result=app(Backups::class)->create();break;
            case 'backup_incremental':abort_unless($module===11,403);$d=$r->validate(['base'=>'required|string|max:100','confirm'=>'required|accepted']);$result=app(Backups::class)->createIncremental($d['base']);$subject=$result['path'];break;
            case 'backup_prune_partial':abort_unless($module===11,403);$d=$r->validate(['name'=>'required|string|max:200','confirm'=>'required|accepted']);$result=app(Backups::class)->prunePartialReviewed($d['name']);$subject=$result['path'];break;
            case 'backup_prune':abort_unless($module===11,403);$d=$r->validate(['name'=>'required|string|max:100','confirm'=>'required|accepted']);$result=app(Backups::class)->pruneReviewed($d['name']);$subject=$result['path'];break;
            case 'update_verify':abort_unless($module===11,403);$r->validate(['archive'=>'required|file|max:524288']);$result=app(Updates::class)->verify($r->file('archive')->getRealPath());$subject=$result['id'];break;
            case 'update_install':abort_unless($module===11,403);$d=$r->validate(['id'=>'required|uuid','confirm'=>'required|accepted','browser_fallback'=>'sometimes|boolean']);$result=$r->boolean('browser_fallback')?app(Updates::class)->install($d['id']):app(Updates::class)->enqueue($d['id']);$subject=$d['id'];if(($result['state']??null)==='queued'){$this->settings->audit($admin->id,'update.queued',$subject,['version'=>$result['version']]);return redirect('/admin/system-update-status');}break;
            case 'campaign':
                abort_unless($module===12,403);
                $d=$r->validate([
                    'category'=>'required|in:system,rewards,achievements,progress,account_security,support,promotion',
                    'ar_title'=>'required|string|max:120','en_title'=>'required|string|max:120',
                    'ar_body'=>'required|string|max:500','en_body'=>'required|string|max:500',
                    'screen'=>'required|in:inbox,reward_claim_context,achievements,worlds_levels,my_account,help_support,missions_events',
                    'world_id'=>'nullable|string|max:100','wall_time'=>'nullable|date_format:Y-m-d\\TH:i',
                    'expires_at'=>'required|date|after:now','user_ids'=>'nullable|string|max:2000']);
                $promo=$d['category']==='promotion';
                if($promo){
                    abort_unless($admin->role==='owner',403);
                    if(time()-(int)$r->session()->get('admin_reauth_at',0)>600)
                        throw \Illuminate\Validation\ValidationException::withMessages(['reauth'=>'أكد كلمة مرور المالك قبل إعداد حملة ترويجية.']);
                    if(empty($d['world_id']))throw \Illuminate\Validation\ValidationException::withMessages(['world_id'=>'اختر عالمًا منشورًا للإعلان.']);
                    app(WorldNotificationImage::class)->resolve($d['world_id']);
                }elseif(!empty($d['world_id'])){
                    app(WorldNotificationImage::class)->resolve($d['world_id']);
                }
                $ids=empty($d['user_ids'])?[]:array_values(array_unique(array_filter(
                    array_map('intval',explode(',',$d['user_ids'])),fn($id)=>$id>0)));
                $target=['screen'=>$promo?'worlds_levels':$d['screen']];
                if(!empty($d['world_id']))$target['world_id']=$d['world_id'];
                $id=(string)Str::uuid();
                DB::table('push_campaigns')->insert(['id'=>$id,'category'=>$d['category'],
                    'title'=>Json::encode(['ar'=>$d['ar_title'],'en'=>$d['en_title']]),
                    'body'=>Json::encode(['ar'=>$d['ar_body'],'en'=>$d['en_body']]),
                    'target'=>Json::encode($target),'audience'=>Json::encode(['user_ids'=>$ids]),
                    'local_wall_time'=>empty($d['wall_time'])?null:str_replace('T',' ',$d['wall_time']),
                    'expires_at'=>\Carbon\CarbonImmutable::parse($d['expires_at'])->utc(),
                    'created_at'=>now(),'updated_at'=>now()]);
                $subject=$id;break;
            case 'campaign_schedule':abort_unless($module===12,403);$d=$r->validate(['id'=>'required|uuid']);$c=DB::table('push_campaigns')->where('id',$d['id'])->first();if(!$c||$c->state!=='draft')throw new \RuntimeException('Campaign must be a draft');
                if($c->category==='promotion'){
                    abort_unless($admin->role==='owner',403);
                    if(time()-(int)$r->session()->get('admin_reauth_at',0)>600)
                        throw \Illuminate\Validation\ValidationException::withMessages(['reauth'=>'أعد تأكيد هوية المالك قبل جدولة الإعلان.']);
                }
                $result=DB::transaction(fn()=>['recipients'=>app(Notifications::class)->schedule($c)]);$subject=$d['id'];break;
            case 'campaign_cancel':abort_unless($module===12,403);$d=$r->validate(['id'=>'required|uuid']);DB::table('push_campaigns')->where('id',$d['id'])->update(['state'=>'cancelled','updated_at'=>now()]);DB::table('push_deliveries')->where('campaign_id',$d['id'])->whereIn('state',['pending','waiting_timezone'])->update(['state'=>'cancelled','updated_at'=>now()]);$subject=$d['id'];break;
            case 'arena_policy':
                abort_unless($module===14&&$admin->role==='owner',403);
                $d=$r->validate(['enabled'=>'required|boolean']);
                $this->settings->set('friends_arena_enabled',(bool)$d['enabled']);
                $result=['enabled'=>(bool)$d['enabled']];$subject='friends-arena';break;
            case 'arena_cancel':
                abort_unless($module===14&&$admin->role==='owner',403);
                $d=$r->validate(['id'=>'required|uuid','confirm'=>'required|accepted']);
                $count=DB::table('friend_challenges')->where('id',$d['id'])
                    ->whereIn('state',['pending','accepted'])->update(['state'=>'cancelled','updated_at'=>now()]);
                $result=['cancelled'=>$count===1];$subject=$d['id'];break;
            case 'settings':abort_unless($module===13&&$admin->role==='owner',403);$result=$this->saveSettings($r);break;
            case 'legal':abort_unless($module===13&&$admin->role==='owner',403);$d=$r->validate(['slug'=>'required|in:privacy,terms,delete-account,help','locale'=>'required|in:ar,en','version'=>'required|string|max:100','body'=>'required|string|min:100|max:100000','approved'=>'required|accepted']);DB::table('legal_documents')->updateOrInsert(['slug'=>$d['slug'],'locale'=>$d['locale']],['version'=>$d['version'],'body'=>$d['body'],'approved'=>true,'published_at'=>now(),'updated_at'=>now(),'created_at'=>now()]);$subject=$d['slug'].':'.$d['locale'];break;
            case 'admin_create':abort_unless($module===13&&$admin->role==='owner',403);$d=$r->validate(['name'=>'required|string|max:100','email'=>'required|email:rfc|max:254|unique:admins,email','password'=>'required|string|min:12|max:128','role'=>'required|in:owner,content,support,analyst']);DB::table('admins')->insert(['name'=>$d['name'],'email'=>strtolower($d['email']),'password'=>Hash::make($d['password']),'role'=>$d['role'],'created_at'=>now(),'updated_at'=>now()]);break;
            default:abort(404);
        }$this->settings->audit($admin->id,$action,$subject,['module'=>$module,'result_keys'=>array_keys($result)]);return back()->with('success','تم تنفيذ العملية وحفظ سجل المراجعة.')->with('result',$result);
        }catch(\Illuminate\Validation\ValidationException $e){throw $e;}catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){throw $e;}catch(\Throwable $e){$this->settings->audit($admin->id,$action.'.failed',null,['module'=>$module,'exception_type'=>get_class($e)]);return back()->withErrors(['operation'=>$e instanceof \RuntimeException?$e->getMessage():'تعذر التنفيذ دون عرض تفاصيل حساسة.']);}
    }
    private function saveSettings(Request $r): array {
        switch($r->string('kind')->toString()){
            case 'firebase':$r->validate(['credentials'=>'required|json|max:30000']);$c=Json::read($r->input('credentials'));if(($c['project_id']??'')!==config('puzzlequest.firebase_project')||($c['type']??'')!=='service_account'||empty($c['private_key'])||!openssl_pkey_get_private($c['private_key']))throw new \RuntimeException('ملف Service Account غير صالح أو مشروعه مختلف.');$this->settings->set('firebase_credentials',$c,true);return ['configured'=>true,'delivery_verified'=>false];
            case 'smtp':$d=$r->validate(['host'=>'required|string|max:255','port'=>'required|integer|between:1,65535','username'=>'required|string|max:255','password'=>'required|string|max:1000','from'=>'required|email:rfc','scheme'=>'required|in:smtp,smtps']);$this->settings->set('smtp',$d,true);return ['configured'=>true,'delivery_verified'=>false];
            case 'google':$d=$r->validate(['client_id'=>['required','string','max:255','regex:/^[0-9]+-[a-zA-Z0-9]+\.apps\.googleusercontent\.com$/D']]);$this->settings->set('google_client_id',$d['client_id']);return ['configured'=>true,'native_login_verified'=>false];
            case 'release_key':$d=$r->validate(['public_key'=>'required|string|max:200']);if(strlen(base64_decode($d['public_key'],true)?:'')!==32)throw new \RuntimeException('Ed25519 public key must contain32 bytes');$this->settings->set('release_public_key',$d['public_key']);return ['configured'=>true];
            case 'php_cli':$d=$r->validate(['path'=>'required|string|max:500']);if(!is_file($d['path'])||str_contains($d['path'],"\0"))throw new \RuntimeException('PHP CLI path does not exist');$this->settings->set('php_cli_path',$d['path']);return ['configured'=>true];
            case 'legal_gate':$r->validate(['reviewed'=>'required|accepted']);if(DB::table('legal_documents')->where('approved',true)->whereNotNull('published_at')->count()!==8)throw new \RuntimeException('اعتمد وانشر الصفحات الأربع باللغتين أولًا.');$this->settings->set('legal_approved',true);$this->settings->set('delete_enabled',$r->boolean('delete_enabled'));return ['legal_approved'=>true];
            default:throw new \RuntimeException('Unknown settings group');
        }
    }
    public function updateStatus(Request $r){$this->allow($r,11);$updates=app(Updates::class);$records=DB::table('system_releases')->orderByDesc('created_at')->limit(10)->get(['id','version','state','backup_path','sha256','updated_at','error']);$evidence=[];if(app()->isDownForMaintenance())foreach($records as$row){$e=$updates->recoveryEvidence($row);if($e)$evidence[$row->id]=$e;}return response()->view('admin.update-status',['records'=>$records,'version'=>$updates->version(),'busy'=>$updates->operationBusy(),'scheduler'=>Updates::schedulerReady(),'maintenance'=>app()->isDownForMaintenance(),'recovery_options'=>$updates->recoveryOptions(),'recovery_evidence'=>$evidence])->header('Cache-Control','private, no-store');}
    public function downloadRecoveryBackup(Request $r,string $id){
        $this->allow($r,11,true);$admin=$r->attributes->get('admin');
        $d=$r->validate(['password'=>'required|string|max:256','confirm'=>'required|accepted']);
        if(!Hash::check($d['password'],$admin->password))return redirect('/admin/system-update-status')->withErrors(['recovery'=>'كلمة المرور غير صحيحة']);
        $stage='verify';
        try{
            $backup=app(Updates::class)->recoveryBackup($id);
            // Local encrypted archive, not user-supplied MIME or a remote disk.
            // BinaryFileResponse avoids a second MIME probe on opaque PQB bytes.
            $stage='response';
            $path=Storage::disk('local')->path($backup['path']);
            $response=response()->download($path,basename($backup['path']),[
                'Content-Type'=>'application/octet-stream',
                'Cache-Control'=>'private, no-store',
            ]);
            $stage='audit';
            $this->settings->audit($admin->id,'update.recovery_backup_download',$id,['sha256'=>$backup['sha256']]);
            return $response;
        }catch(\Throwable $e){
            // Log only the fixed operation stage and exception class, not the
            // private filesystem path, password, archive or exception message.
            \Illuminate\Support\Facades\Log::warning('pq.recovery.backup_download_refused',['stage'=>$stage,'exception'=>get_class($e)]);
            return redirect('/admin/system-update-status')->withErrors(['recovery'=>'تعذر تنزيل النسخة الموثقة ('.$stage.'). لا تستخدم نسخة غير موثقة.']);
        }
    }
    public function recoverUpdate(Request $r){
        $this->allow($r,11,true);$admin=$r->attributes->get('admin');
        $d=$r->validate(['id'=>'required|uuid','action'=>'required|in:cancel_pre_apply,finish,resume,resume_browser,cancel_unstarted','password'=>'required|string|max:256','confirm'=>'required|accepted']);
        if(!Hash::check($d['password'],$admin->password))return redirect('/admin/system-update-status')->withErrors(['recovery'=>'كلمة المرور غير صحيحة']);
        try{
            $this->settings->audit($admin->id,'update.recovery_requested',$d['id'],['action'=>$d['action']]);
            $result=app(Updates::class)->recoverInterrupted($d['id'],$d['action']);
            $this->settings->audit($admin->id,'update.recovery_completed',$d['id'],$result);
            return redirect('/admin/system-update-status')->with('success',($result['queued']??false)?'تم تأكيد الاستئناف؛ ينتظر المجدول.':'تم إنهاء مرحلة الاسترجاع بأمان.');
        }catch(\Throwable $e){return redirect('/admin/system-update-status')->withErrors(['recovery'=>'لم يتم إنهاء الاسترجاع؛ راجع الحالة. لا تعِد تطبيق التحديث.']);}
    }
    public function downloadBackup(Request $r,string $name){abort_unless($r->attributes->get('admin')->role==='owner',403);abort_unless(preg_match('/^[A-Za-z0-9-]+\.pqb$/D',$name)&&Storage::disk('local')->exists('backups/'.$name),404);return Storage::disk('local')->download('backups/'.$name);}
    public function supportImage(Request $r,string $id){$this->allow($r,10);$t=DB::table('support_tickets')->where('id',$id)->first();abort_unless($t&&$t->image_path&&Storage::disk('local')->exists($t->image_path),404);return response()->file(Storage::disk('local')->path($t->image_path),['Cache-Control'=>'no-store']);}
}
