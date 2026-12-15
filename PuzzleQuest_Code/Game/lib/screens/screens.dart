import '../widgets/puzzle_dialog.dart';
import 'dart:async';
import 'dart:math' as math;
import 'dart:io';
import 'package:path_provider/path_provider.dart';
import 'package:share_plus/share_plus.dart';
import 'package:image_picker/image_picker.dart' as picker;
import 'package:flutter/material.dart';
import 'package:country_picker/country_picker.dart';
import 'package:flutter/services.dart';
import '../core/api.dart';
import '../core/ads_service.dart';
import '../core/offline_download_task.dart';
import '../core/ad_policy.dart';
import '../core/meta_app_events.dart';
import '../core/push_service.dart';
import '../core/models.dart';
import '../core/session.dart';
import '../core/theme.dart';
import '../widgets/pq_widgets.dart';
import '../widgets/component_library.dart';
import '../widgets/verified_level_image.dart';
import '../widgets/waterfall_motion.dart';
import '../widgets/reward_shine.dart';
import '../widgets/home_action_buttons.dart';
import '../widgets/puzzle_action_blocker.dart';
import '../widgets/level_tile_lighting.dart';
import '../widgets/mission_claim_button.dart';
import '../widgets/world_card_lighting.dart';
import '../widgets/avatar_picker.dart';
import '../widgets/published_village_scene.dart';
import '../widgets/world_progress.dart';
import '../widgets/world_image_reveal.dart';
import '../game/gameplay.dart';
import 'player_wallet_screen.dart';
import 'friends_arena_screen.dart';
import '../core/content.dart';
import '../core/studio_artwork.dart';
import 'dart:typed_data';

/// Keep a first-clear bonus visible when AdMob has no fill or consent is pending.
/// The actual ad is still gated by the publisher policy and Google SSV.
@visibleForTesting
bool shouldOfferStageBonus(Map<String,dynamic> result,{
  required bool alreadyClaimed,
  required bool authenticated,
  required bool offline,
}) => number(result['coins_awarded'])>0 && !alreadyClaimed &&
  result['bonus_coins_claimed']!=true && authenticated && !offline;

const _screenTitles=<int, List<String>>{
  1:['شاشة البداية','Splash'],2:['قريتي','My Village'],3:['العوالم','Worlds'],
  4:['المراحل','Levels'],5:['معاينة المرحلة','Level Preview'],6:['اللعب','Gameplay'],
  7:['انتهت المرحلة','Level Complete'],8:['المهام والأحداث','Missions & Events'],
  9:['المجموعة','Collections'],10:['الترتيب الأسبوعي العالمي','Weekly Global'],
  11:['المتجر','Shop'],12:['الملف والإعدادات','Profile & Settings'],
  13:['عرض الصورة','Full Image'],14:['التلميحات','Hints'],15:['إيقاف مؤقت','Pause'],
  16:['صندوق المكافأة','Reward Chest'],17:['معاينة الصورة','Full Image Reward'],
  18:['مرحبًا في PuzzleQuest','Welcome'],19:['تسجيل الدخول','Sign In'],
  20:['إنشاء حساب','Create Account'],21:['رمز التحقق','Email Verification'],
  22:['نسيت كلمة المرور','Forgot Password'],23:['إعادة تعيين كلمة المرور','Reset Password'],
  24:['اللعب كضيف','Play as Guest'],25:['اختر شخصية','Choose Avatar'],
  26:['حسابي','My Account'],27:['تعديل الملف','Edit Profile'],
  28:['الخصوصية والأمان','Privacy & Security'],29:['حفظ تقدم الضيف','Save Guest Progress'],
  30:['حذف الحساب','Delete Account'],31:['طريقة اللعب','Tutorial'],
  32:['تطوير القرية','Village Upgrades'],33:['المكافأة اليومية','Daily Reward'],
  34:['الإنجازات','Achievements'],35:['صندوق الوارد','Inbox'],
  36:['المساعدة والدعم','Help & Support'],37:['الاتصال','Connection Recovery'],
  38:['الإعلان غير متاح','Ad Unavailable'],39:['حالات النظام','System States'],
  40:['خيارات الخصوصية','Privacy Consent'],
  41:['محفظتي','My Wallet'],42:['تحدي الأصدقاء','Friends Arena'],
};

/// Ordered CMS levels only: never skip a locked or unpublished stage.
@visibleForTesting
LevelSpec? nextPlayableStageInWorld(List<LevelSpec> levels,LevelSpec completed) {
  final sameWorld=levels.where((level)=>level.worldId==completed.worldId).toList();
  final index=sameWorld.indexWhere((level)=>level.id==completed.id);
  if(index<0||index+1>=sameWorld.length)return null;
  final next=sameWorld[index+1];
  return next.unlocked&&next.published?next:null;
}

class ScreenPage extends StatefulWidget {
  const ScreenPage({super.key,required this.session,required this.id,this.extra=const {}});
  final PuzzleSession session;final int id;final Map<String,dynamic> extra;
  @override State<ScreenPage> createState()=>_ScreenPageState();
}
class _ScreenPageState extends State<ScreenPage> with WidgetsBindingObserver {
  final StudioArtworkStore _shopArtStore=StudioArtworkStore();
  final Map<String,Future<File?>> _shopArtLoads={};
  final Map<String,OfflineDownloadTask> _offlineTasks={};
  final Set<String> _offlineTaskLoading={};
  final Set<String> _offlineTaskBusy={};
  final Set<String> _offlineAdPreparing={};
  bool _preparingNavigation=false;
  bool _completionPending = false;
  bool _bonusCoinsClaimed = false;
  String? _pendingBonusRewardId;
  String? _pendingBonusAttemptId;
  bool _bonusAutoChecking=false;

  Future<void> _recoverBonusAutomatically() async {
    if(!mounted || id!=7 || !s.authenticated||!s.foreground||!(ModalRoute.of(context)?.isCurrent??true))return;
    final bearer=s.api.token;
    final attempt='${obj(widget.extra['result'])['id']??''}';
    if(attempt.isEmpty || _bonusCoinsClaimed)return;
    try{
      final saved=await RewardedAdsService(s).pendingRewardId(
        attemptId:attempt,kind:'bonus_coins');
      if(saved!=null&&mounted&&s.api.token==bearer&&s.foreground&&(ModalRoute.of(context)?.isCurrent??true))_trackBonusVerification(attempt,saved);
    }catch(_){/* Return to result later; the proof is stored locally. */}
  }

  void _trackBonusVerification(String attempt,String rewardId){
    if(!mounted)return;
    if(_pendingBonusAttemptId!=attempt || _pendingBonusRewardId!=rewardId){
      setState((){
        _pendingBonusAttemptId=attempt;
        _pendingBonusRewardId=rewardId;
      });
    }
    if(_bonusAutoChecking)return;
    _bonusAutoChecking=true;
    unawaited(_verifyBonusAutomatically(attempt,rewardId));
  }

  Future<void> _verifyBonusAutomatically(String attempt,String rewardId) async {
    final bearer=s.api.token;
    try{
      final status=await RewardedAdsService(s).waitForGrant(
        attemptId:attempt,kind:'bonus_coins',requestId:rewardId,
        isActive:()=>mounted&&id==7&&s.foreground&&s.api.token==bearer&&
          (ModalRoute.of(context)?.isCurrent??true)&&_pendingBonusRewardId==rewardId);
      if(!mounted||s.api.token!=bearer||!s.foreground||!(ModalRoute.of(context)?.isCurrent??true)||_pendingBonusRewardId!=rewardId)return;
      if(status['confirmed']==true){
        setState((){
          _bonusCoinsClaimed=true;
          _pendingBonusRewardId=null;
          _pendingBonusAttemptId=null;
        });
        _successNotice(s.tr('تمت إضافة 500 عملة تلقائيًا بعد تحقق Google.',
          '500 coins credited automatically after Google verification.'));
      }else if(status['ad_not_completed']==true){
        setState((){
          _pendingBonusRewardId=null;
          _pendingBonusAttemptId=null;
        });
      }
    }finally{_bonusAutoChecking=false;}
  }

  @override void didChangeAppLifecycleState(AppLifecycleState state){
    if(state==AppLifecycleState.resumed){unawaited(_refreshVisible());unawaited(_refreshRecentActivity());}
    if(state==AppLifecycleState.resumed&&id==21&&mounted&&(ModalRoute.of(context)?.isCurrent??true)){
      setState((){if(_otpWait==0)_resendAvailableAt=null;});
    }
    if(state==AppLifecycleState.resumed && id==7){
      unawaited(_recoverBonusAutomatically());
    }
  }
  LevelSpec? _pinnedGameplayLevel;
  bool? _pinnedPracticeMode;
  int _levelPage = 0;
  int _tutorialStep = 0;
  bool _showEvents = false;
  bool _showBadges = false;
  String _leaderboardScope='global';
  bool _badgeGlow=false,_marqueeLeft=false;
  Map<String,dynamic> _recentPublicEvent={};
  DateTime? _recentPublicVerified;
  bool _recentPublicLoading=false;
  DateTime? _recentPublicAttempt;
  Future<void> _refreshRecentActivity() async {
    if(id!=2||!mounted||_recentPublicLoading||!s.foreground||s.offline||!(ModalRoute.of(context)?.isCurrent??true))return;
    final now=DateTime.now();
    if(_recentPublicAttempt!=null&&now.difference(_recentPublicAttempt!)<Duration(seconds:s.activityRefreshSeconds))return;
    _recentPublicAttempt=now;
    _recentPublicLoading=true;
    try{
      final data=await s.api.get('activity/recent',background:true);
      if(mounted&&s.foreground&&(ModalRoute.of(context)?.isCurrent??true))setState((){_recentPublicEvent=obj(data['event']);_recentPublicVerified=DateTime.now();});
    }catch(_){/* Keep the last verified public event briefly, not an empty row. */}
    finally{_recentPublicLoading=false;}
  }
  bool _visibleRefreshing=false;
  DateTime? _visibleRefreshAt;
  Future<void> _refreshVisible() async {
    if(!mounted||_visibleRefreshing||!s.foreground||!s.authenticated||s.offline||s.busy||
       id==6||s.gameplayMounted||!(ModalRoute.of(context)?.isCurrent??true))return;
    final now=DateTime.now();
    if(_visibleRefreshAt!=null&&now.difference(_visibleRefreshAt!)<Duration(seconds:s.visibleRefreshSeconds))return;
    _visibleRefreshAt=now;
    _visibleRefreshing=true;
    final bearer=s.api.token;
    try{
      await s.refreshVisibleSession(catalog:const {2,3,4,5,32}.contains(id));
      if(!mounted||s.api.token!=bearer||!s.foreground||!(ModalRoute.of(context)?.isCurrent??true))return;
      final paths=_queries.keys.where((path)=>const {'missions','collections','village','shop','rewards/daily','inbox'}.contains(path)).toList();
      final fresh=await Future.wait(paths.map((path)async{
        try{return MapEntry(path,await s.fetch(path,path,background:true));}catch(_){return MapEntry<String,Map<String,dynamic>?>(path,null);}
      }));
      if(mounted&&s.api.token==bearer&&s.foreground&&(ModalRoute.of(context)?.isCurrent??true))setState((){
        for(final entry in fresh){if(entry.value!=null&&_queries.containsKey(entry.key))_queries[entry.key]=Future.value(entry.value!);}
      });
    }finally{_visibleRefreshing=false;}
  }
  int _homeWorldIndex=0;
  late final PageController _homeScenePages;
  late final PageController _homeCollectionPages;
  late final PageController _collectionWorldPages;
  String? _selectedBuilding;
  final _gameplayKey = GlobalKey<PuzzleGameplayState>();
  PuzzleSession get s=>widget.session;
  int get id=>widget.id;
  int _seenRecoveryEpoch=0;
  int _seenCatalogEpoch=0;
  String? _seenBearer;
  int _screenIdentityEpoch=0;
  bool _seenRevoked=false;
  @override void didUpdateWidget(covariant ScreenPage oldWidget){
    super.didUpdateWidget(oldWidget);
    if(!identical(oldWidget.session,widget.session)){
      oldWidget.session.removeListener(_onRecoveredSession);
      oldWidget.session.scheduler.remove(this);
      _registerVisibleTasks();
      _seenRecoveryEpoch=widget.session.recoveryEpoch;
      _seenCatalogEpoch=widget.session.catalogEpoch;
      _seenBearer=widget.session.api.token;
      widget.session.addListener(_onRecoveredSession);
      _queries.clear();
      _visibleRefreshAt=null;
      _recentPublicAttempt=null;
      _recentPublicVerified=null;
      _recentPublicEvent={};
      _offlineTasks.clear();
    }
  }
  void _onRecoveredSession(){
    if(!mounted)return;
    final bearerChanged=_seenBearer!=widget.session.api.token||_seenRevoked!=widget.session.reauthenticationRequired;
    if(bearerChanged){
      _seenBearer=widget.session.api.token;_seenRevoked=widget.session.reauthenticationRequired;_screenIdentityEpoch++;
      _visibleRefreshAt=null;
      _recentPublicAttempt=null;
      _recentPublicVerified=null;
      _recentPublicEvent={};
      _offlineTasks.clear();_offlineTaskBusy.clear();_offlineAdPreparing.clear();
      _pendingBonusAttemptId=null;_pendingBonusRewardId=null;_bonusCoinsClaimed=false;
      _consentLoaded=false;_supportAttachment=null;
      _nameField.clear();_emailField.clear();_passwordField.clear();_confirmPasswordField.clear();
      _codeField.clear();_titleField.clear();_descriptionField.clear();
    }
    final recovered=widget.session.recoveryEpoch!=_seenRecoveryEpoch;
    final catalogUpdated=widget.session.catalogEpoch!=_seenCatalogEpoch;
    if(!recovered&&!catalogUpdated&&!bearerChanged)return;
    _seenRecoveryEpoch=widget.session.recoveryEpoch;
    _seenCatalogEpoch=widget.session.catalogEpoch;
    if(catalogUpdated){
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if(!mounted)return;
        final index=_homeWorldIds().indexOf(s.selectedWorldId);
        if(index<0)return;
        _homeWorldIndex=index;
        for(final controller in [_homeScenePages,_homeCollectionPages,_collectionWorldPages]){
          if(controller.hasClients)controller.jumpToPage(index);
        }
      });
    }
    // Already visible worlds and village imagery react to newly published
    // server revisions. Only recovery invalidates personal-data queries.
    setState((){
      if(recovered||bearerChanged)_queries.clear();
    });
  }
  Future<void> _navigate(int target,[Map<String,dynamic> extra=const {}]) async {
    // Show a blocking loader for foreground I/O; hide it before the route
    // is pushed so browsing a stage never leaves a stuck loading overlay.
    if(_preparingNavigation)return;
    // Save and pause the in-flight puzzle before navigating via the footer.
    if(id==6){
      final gameplay=_gameplayKey.currentState;
      if(gameplay!=null && !await gameplay.prepareToLeave())return;
      if(!mounted)return;
    }
    _preparingNavigation=true;
    if(mounted)setState((){});
    try{
      if(target==4 && extra['world'] is String){
        await s.chooseWorld(extra['world'] as String);
      }
      if((target==2||target==3||target==4||target==5) &&
         s.authenticated&&!s.offline){
        unawaited(s.refreshCatalog().catchError((Object _){}));
      }
      if(!mounted)return;
    }finally{
      _preparingNavigation=false;
      if(mounted)setState((){});
    }
    if(!mounted)return;
    if(id==6){
      // Prevent a paused gameplay route from remaining in the back stack.
      await Navigator.pushReplacement(context,MaterialPageRoute(
        builder:(_)=>ScreenPage(session:s,id:target,extra:extra)));
    }else{
      await Navigator.push(context,MaterialPageRoute(
        builder:(_)=>ScreenPage(session:s,id:target,extra:extra)));
    }
    if(mounted)setState((){
      if(id==2||id==3||id==4){
        _queries.remove('collections');
        _queries.remove('village');
        _queries.remove('missions');
      }
    });
  }
  void _home() {
    final session=s;
    Navigator.of(context).pushAndRemoveUntil(
      MaterialPageRoute(builder:(_)=>ScreenPage(session:session,id:2)),
      (_)=>false);
    // A fresh catalog can change the village image without a new APK.
    if(session.authenticated&&!session.offline){
      unawaited(session.refreshCatalog().catchError((Object _) {}));
    }
  }
  bool _handlingAction=false;
  Future<void> _perform(Future<void> Function() body, {int? next}) async {
    if(_handlingAction)return; // UI double taps must not double-spend.
    _handlingAction=true;
    if(mounted)setState((){}); // Lock input and reveal loading immediately.
    try{await body();if(!mounted){return;}if(next!=null) {if(next==2){_home();}else{_navigate(next);}} else {setState((){});}}
    catch (e) {
      if (mounted) await showPuzzleMessage(context, _errorText(e), warning: true);
    }
    finally{
      _handlingAction=false;
      if(mounted)setState((){}); // Always unlock on completion or failure.
    }
  }
  String _errorText(Object e) {
    if(e is RewardedAdException) {
      return switch(e.code) {
        'unavailable' => s.tr('تعذر تحميل إعلان المكافأة. حاول لاحقًا.', 'Rewarded ad failed to load. Please retry later.'),
        'no_fill' => s.tr('لا يوجد إعلان مكافأة متاح حاليًا من Google. حاول بعد قليل.',
          'Google has no rewarded ad available right now. Please retry later.'),
        'not_ready' => s.tr('إعلانات المكافآت غير مفعّلة حاليًا، جرّب لاحقًا.', 'Rewarded ads are not currently available.'),
         'in_progress' => s.tr('يوجد إعلان مكافأة قيد العرض بالفعل.', 'A rewarded ad is already in progress.'),
        _ => s.tr('تعذر عرض إعلان المكافأة. حاول لاحقًا.', 'Unable to show rewarded ad. Please try again.'),
      };
    }
    if(e is ApiException){if(e.status==0)return s.tr('لا يوجد اتصال بالخادم. حاول لاحقًا.','Cannot connect to server. Try again.');
      if(e.status==401)return s.tr('بيانات الدخول غير صحيحة','Invalid credentials');
      if(e.status==503)return s.tr('الخادم غير متاح الآن. استمر في اللعب المحلي.','Server unavailable. Continue offline practice.');
      switch(e.message){
        case 'ad_request_pending':
          return s.tr('يوجد إعلان مكافأة آخر قيد الانتظار. حاول لاحقًا.',
              'Another reward request is pending. Please try later.');
        case 'ad_configuration_changed':
        case 'admob_not_configured':
        case 'paid_ads_not_approved':
        case 'rewarded_disabled':
          return s.tr('إعلان المكافأة غير متاح من السيرفر حاليًا.',
              'Rewarded ads are not enabled on the server right now.');
        case 'bonus_already_claimed':
          return s.tr('تم إضافة مكافأة هذه المرحلة بالفعل.',
              'This stage bonus has already been credited.');
        case 'bonus_only_for_first_completion':
          return s.tr('مكافأة المضاعفة متاحة لأول إكمال للمرحلة فقط.',
              'The bonus is only available for the first completion.');
        case 'email_unavailable_use_login_or_recovery':
          return s.tr('البريد مسجل بالفعل. استخدم تسجيل الدخول أو استعادة كلمة المرور.',
            'Email already registered. Sign in or recover your password.');
        case 'weak_password':case 'compromised_password':
          return s.tr('اختر كلمة مرور أقوى وغير مكشوفة من قبل.','Choose a stronger, uncompromised password.');
        case 'password_safety_service_unavailable':
          return s.tr('فحص أمان كلمة المرور غير متاح الآن. حاول لاحقًا.','Password safety check unavailable. Retry later.');
        case 'invalid_guest_session':
          return s.tr('انتهت جلسة الضيف. أعد الدخول.','Guest session expired. Sign in again.');
      }
      switch (e.message) {
        case 'building_goal_not_met':
          return s.tr('أكمل المرحلة المطلوبة والمذكورة تحت المبنى، وبعدها جرّب الترميم مرة تانية.',
            'Complete the required level shown below the building, then try restoring it again.');
        case 'building_stage_changed':
          return s.tr('حالة المبنى اتغيّرت. ارجع لشاشة القرية وافتحه تاني.',
            'The building has changed. Open it again from your village.');
        case 'insufficient_coins':
        case 'insufficient_balance':
          return s.tr('رصيد العملات غير كافٍ لإتمام العملية.', 'You don’t have enough coins for this action.');
        default:
          return s.tr('تعذّر إتمام العملية. حاول مرة تانية.', 'Couldn’t complete the action. Please try again.');
      }
    }
    return s.tr('حدث خطأ. حاول مرة تانية.', 'Something went wrong. Please try again.');
  }
  String _title()=>s.arabic?_screenTitles[id]![0]:_screenTitles[id]![1];
  @override Widget build(BuildContext context){
    if (id == 1) return _blocking(Scaffold(body: SafeArea(child: _splash())));
    if (id == 2) {
      return _blocking(Scaffold(
        bottomNavigationBar:_bottomNavigation(),
        body: SafeArea(bottom:false,
        child: LayoutBuilder(builder: (context, bounds) {
          return Center(child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 560),
            child: Column(children: [
              Expanded(child: _homeScreen()),
            ]),
          ));
        }),
      )));
    }
    final showGameFooter=((id>=2 && id<=17) || (id>=25 && id<=42)) && !(id==6&&widget.extra['challenge_mode']=='live');
    return _blocking(Scaffold(
      bottomNavigationBar:showGameFooter?_bottomNavigation():null,
      body:PQBackdrop(bright:[2,3,4].contains(id),child:SafeArea(bottom:false,child:Column(children:[
        if (const [3, 4, 5, 8, 9, 10, 11, 33].contains(id))
          _worldsHeader(title: id == 33 ? s.tr('تسجيل الدخول اليومي', 'Daily check-in') : id == 4 ? _levelWorldName : id == 5 && _currentLevel != null
            ? s.tr('المرحلة ${_currentLevel!.code}', 'Level ${_currentLevel!.code}') : null)
        else if (s.authenticated && id != 6) _villageHeader()
        else if (id != 18 && id != 6) Padding(
          padding: const EdgeInsets.symmetric(horizontal: 15),
          child: Row(children: [
            if (id==7) _completedHeaderArrow()
            else BackButton(onPressed: () => Navigator.maybePop(context)),
            Expanded(child: PQTopBar(session: s, title: _title())),
            _languageIcon(),
          ]),
        ),
        Expanded(child:_body()),
      ]))),
    ));
  }
  Widget _blocking(Widget page)=>PuzzleActionBlocker(
    busy:_handlingAction||_preparingNavigation,
    label:_preparingNavigation
      ?s.tr('جاري فتح الصفحة...', 'Opening page...')
      :s.tr('جاري تنفيذ العملية...', 'Processing...'),
    child:page,
  );
  Widget _villageHomeButton() => IconButton(
    tooltip: s.tr('العودة إلى قريتي', 'Back to My Village'),
    constraints: const BoxConstraints.tightFor(width: 80, height: 48),
    padding: const EdgeInsets.all(4),
    onPressed: () async {
      final gameplay = _gameplayKey.currentState;
      if (gameplay != null && !await gameplay.prepareToLeave()) return;
      if (mounted) _home();
    },
    icon: Image.asset('assets/branding/logo.png',
      width: 72, height: 40, fit: BoxFit.contain, excludeFromSemantics: true),
  );

  Widget _completedHeaderArrow() => IconButton(
    key:const ValueKey('completed-header-next-stage'),
    tooltip:s.tr('المرحلة التالية','Next Level'),
    onPressed:_handlingAction?null:()=>_perform(_openNextStage),
    icon:const Icon(Icons.arrow_forward_rounded),
  );

  Widget _languageIcon()=>IconButton(
    key:const ValueKey('language-header-icon'),
    tooltip:s.tr('تغيير اللغة','Change language'),
    visualDensity:VisualDensity.compact,
    onPressed:()=>s.setLanguage(!s.arabic),
    icon:const Icon(Icons.language_rounded,color:PQColors.gold,size:22),
  );
  Widget _villageHeader() => Padding(
    padding: const EdgeInsets.symmetric(horizontal: 8),
    child: Row(children: [
      Expanded(child: Row(children: [
        if(id==7) _completedHeaderArrow()
        else BackButton(onPressed: () => Navigator.maybePop(context)),
        Expanded(child: Text(_title(), maxLines: 2, overflow: TextOverflow.ellipsis,
          style: Theme.of(context).textTheme.titleSmall)),
      ])),
      _languageIcon(),
      _villageHomeButton(),
      Expanded(child: Align(alignment: AlignmentDirectional.centerEnd,
        child: FittedBox(fit: BoxFit.scaleDown, child: Row(children: [
          PQHUDCurrency(label: s.tr('العملات', 'Coins'), amount: s.coins),
          const SizedBox(width: 4),
          PQHUDCurrency(label: s.tr('النجوم', 'Stars'), amount: s.stars,
            icon: Icons.star_rounded),
        ])),
      )),
    ]),
  );

  Widget _bottomNavigation()=>SafeArea(top:false,child:Container(
    key:const ValueKey('game-footer'),
    color:PQColors.background.withValues(alpha:.92),
    height:(MediaQuery.sizeOf(context).height*.081).clamp(58.0,70.0),
    child:Row(mainAxisAlignment:MainAxisAlignment.spaceAround,children:[
      _nav(Icons.home_filled,2,s.tr('الرئيسية','Home')),
      _nav(Icons.public,3,s.tr('العوالم','Worlds')),
      _nav(Icons.groups_rounded,42,s.tr('الأصدقاء','Friends')),
      _nav(Icons.assignment_turned_in,8,s.tr('المهام','Missions')),
      _nav(Icons.storefront,11,s.tr('المتجر','Shop')),
      _nav(Icons.account_balance_wallet_rounded,41,s.tr('المحفظة','Wallet')),
    ]),
  ));
  /// Navigation art uses actual bundled imagery, including the shop footer.
  Widget _nav(IconData icon,int target,String label){
    final compact=(MediaQuery.sizeOf(context).height/844).clamp(.72,1.0).toDouble();
    final art=switch(target){
      2=>'assets/design/art/worlds/green_valley.png',
      3=>'assets/design/art/worlds/floating_island.png',
      8=>'assets/design/art/rewards/puzzle_piece.png',
      9=>'assets/design/art/worlds/green_valley_puzzle_thumb.png',
      10=>'assets/ui/buttons/rank_art.png',
      11=>'assets/design/art/rewards/coins_stack.png',
      _=>'assets/design/art/rewards/treasure_chest.png',
    };
    return Expanded(child:InkWell(
      onTap:target==id?null:()=>_navigate(target),
      child:Column(mainAxisAlignment:MainAxisAlignment.center,children:[
        if(target==8)Stack(clipBehavior:Clip.none,children:[
          Image.asset(art,width:32*compact,height:32*compact,fit:BoxFit.contain,
            excludeFromSemantics:true),
          if(s.authenticated&&!s.offline)
          FutureBuilder<Map<String,dynamic>>(
            future:_queries.putIfAbsent('missions',
              ()=>s.fetch('missions','missions')),
            builder:(context,snapshot){
              final data=snapshot.data??s.cached('missions');
              final pending=arr(data['missions']).map(obj)
                .where((m)=>m['eligible']==true && m['claimed']!=true).length;
              if(pending==0)return const SizedBox.shrink();
              return PositionedDirectional(top:-6,end:-9,child:AnimatedOpacity(
                opacity:_badgeGlow?1:.35,
                duration:const Duration(milliseconds:550),
                child:Container(
                  constraints:const BoxConstraints(minWidth:19,minHeight:19),
                  decoration:const BoxDecoration(
                    color:Color(0xFFF9C74F),shape:BoxShape.circle),
                  alignment:Alignment.center,
                  padding:const EdgeInsets.all(2),
                  child:Text('$pending',textDirection:TextDirection.ltr,
                    style:const TextStyle(fontSize:10,fontWeight:FontWeight.w900,
                      color:Color(0xFF21113C))),
                )));
            }),
        ])
        else if(target==42)Icon(Icons.groups_rounded,size:32*compact,color:PQColors.gold)
        else if(target==41)PlayerWalletIcon(size:32*compact)
        else Image.asset(art,width:32*compact,height:32*compact,fit:BoxFit.contain,
          excludeFromSemantics:true),
        FittedBox(fit:BoxFit.scaleDown,child:Text(label,maxLines:1,
          style:TextStyle(fontSize:math.max(9,10*compact),
            color:target==id?PQColors.gold:PQColors.white))),
      ]),
    ));
  }
  Widget _body(){switch(id){
    case 1:return _splash(); case 2:return _homeScreen();case 3:return _worlds();
    case 4:return _levels();case 5:return _levelPreview();case 6:return _play();case 7:return _complete();
    case 8:return _missions();case 9:return _collections();case 10:return _leaderboard();
    case 11:return _shop();case 12:return _profileSettings();case 13:return _gameOverlayInfo('full');
    case 14:return _gameOverlayInfo('hint');case 15:return _gameOverlayInfo('pause');
    case 16:return _chest();case 17:return _gameOverlayInfo('preview');
    case 18:return _welcome();case 19:return _signIn();case 20:return _register();
    case 21:return _otp();case 22:return _forgot();case 23:return _reset();case 24:return _guest();
    case 25:return _avatars();case 26:return _account();case 27:return _editProfile();
    case 28:return _privacy();case 29:return _guestMerge();case 30:return _deleteAccount();
    case 31:return _tutorial();case 32:return _village();case 33:return _daily();
    case 34:return _achievements();case 35:return _inbox();case 36:return _support();
    case 37:return _connection();case 38:return _adUnavailable();case 39:return _systemStates();
    case 40:return _consent();case 41:return PlayerWalletScreen(session:s,
      onOpenPicture:_openCompletedPicture);
    case 42:return FriendsArenaScreen(
      session:s,initialFriendCode:widget.extra['friend_code']?.toString(),
      onPlay:(challengeId,levelId,mode)=>unawaited(_openArenaAttempt(challengeId,levelId,mode)),
      onSelectStage:(level)=>showFriendChallengePicker(context,s,level));
    default:return PQEmpty(text:_title());
  }}
  bool _openingArenaAttempt=false;
  Future<void> _openArenaAttempt(String challengeId,String levelId,String mode)async{
    if(_openingArenaAttempt||s.activeGameplayChallenge!=null||s.offline||s.reauthenticationRequired)return;
    final session=s,reservation=Object();
    if(!session.claimArenaNavigation(reservation))return;
    _openingArenaAttempt=true;
    final bearer=s.api.token;
    try{
      final match=await s.api.get('social/challenges/$challengeId');
      if(!mounted||s.api.token!=bearer||s.activeGameplayChallenge!=null||match['state']!='accepted'||match['mode']!=mode||match['level_id']!=levelId)return;
      if(s.level(levelId)==null)await s.refreshCatalog();
      if(!mounted||s.api.token!=bearer||s.activeGameplayChallenge!=null||s.level(levelId)==null||!s.foreground)return;
      await _navigate(6,{'level':levelId,'challenge':challengeId,'challenge_mode':mode,
        if(mode=='live'&&match['phase']=='active'&&match['start_confirmed']==true)'setup_remaining_ms':45000
        else if(mode=='live'&&number(match['setup_deadline_ms'])>0&&number(match['server_time_ms'])>0)
          'setup_remaining_ms':number(match['setup_deadline_ms'])-number(match['server_time_ms'])});
    }catch(e){if(mounted&&s.api.token==bearer)_notice(_errorText(e));}
    finally{session.releaseArenaNavigation(reservation);_openingArenaAttempt=false;}
  }
  Widget _scroll(Widget child)=>SingleChildScrollView(padding:const EdgeInsets.fromLTRB(16,8,16,24),child:child);
  Widget _stack(List<Widget> children)=>Column(crossAxisAlignment:CrossAxisAlignment.stretch,children:children);
  Widget _splash() => LayoutBuilder(builder: (context, bounds) {
    final scale = math.min(1.0, math.min(bounds.maxWidth / 390, bounds.maxHeight / 844));
    final displayedProgress=s.ready?1.0:s.startupProgress;
    return Center(child: SizedBox(width: 390 * scale, height: 844 * scale,
      child: Stack(children: [
        Positioned(left: 48 * scale, top: 160 * scale,
          width: 294 * scale, height: 360 * scale,
          child: DecoratedBox(decoration: _splashPanel())),
        Positioned(left: 48 * scale, top: 185 * scale,
          width: 294 * scale, height: 300 * scale,
          child: Image.asset('assets/branding/logo.png', fit: BoxFit.contain)),
        Positioned(left: 32 * scale, top: 728 * scale,
          width: 326 * scale, height: 56 * scale,
          child: Container(decoration: _splashPanel(),
            padding: EdgeInsets.symmetric(horizontal: 8 * scale),
            child: Column(mainAxisAlignment: MainAxisAlignment.center, children: [
            Row(children:[
              Expanded(child:Text(s.tr('جارٍ التحميل…', 'Loading…'),
                maxLines:1,style:TextStyle(fontSize:12*scale))),
              Text('${(displayedProgress*100).round()}%',
                key:const ValueKey('splash-loading-percent'),
                textDirection:TextDirection.ltr,
                style:TextStyle(fontSize:12*scale,fontWeight:FontWeight.bold)),
            ]),
            SizedBox(height:4*scale),
            Semantics(
              label:s.tr('تقدم تحميل التطبيق','App startup progress'),
              value:'${(displayedProgress*100).round()}%',
              child:ClipRRect(borderRadius:BorderRadius.circular(8),
                child:TweenAnimationBuilder<double>(
                  tween:Tween<double>(begin:0,end:displayedProgress),
                  duration:s.reduceMotion || MediaQuery.disableAnimationsOf(context)
                    ?Duration.zero:const Duration(milliseconds:180),
                  builder:(context,value,_)=>LinearProgressIndicator(
                    key:const ValueKey('splash-loading-progress'),
                    value:value,minHeight:7*scale,color:PQColors.gold,
                    backgroundColor:PQColors.background),
                )),
            ),
          ]))),
      ]),
    ));
  });
  BoxDecoration _splashPanel() => BoxDecoration(
    color: const Color(0xFF211D47),
    border: Border.all(color: const Color(0xFF655A8A)),
    borderRadius: BorderRadius.circular(10),
  );
  Widget _authLayout(List<Widget> children, {bool welcome = false}) => LayoutBuilder(
    builder: (context, bounds) => Stack(fit: StackFit.expand, children: [
      SingleChildScrollView(
        keyboardDismissBehavior: ScrollViewKeyboardDismissBehavior.onDrag,
        padding: const EdgeInsets.symmetric(horizontal: 24, vertical: 16),
        child: Center(child: ConstrainedBox(
          constraints: BoxConstraints(maxWidth: 326,
            minHeight: welcome ? math.max(0.0, bounds.maxHeight - 32) : 0),
          child: Column(crossAxisAlignment: CrossAxisAlignment.stretch,
            mainAxisAlignment: welcome ? MainAxisAlignment.spaceBetween : MainAxisAlignment.start,
            children: children),
        )),
      ),
    ]),
  );

  Widget _authArt(String icon) => Center(child: Image.asset(
    'assets/design/ui/icons/$icon.png', width: 96, height: 96,
    fit: BoxFit.contain, excludeFromSemantics: true,
  ));

  Widget _welcome() => _authLayout([
    Padding(padding: const EdgeInsets.only(top: 48),
      child: Image.asset('assets/branding/logo.png', width: 198, height: 160, fit: BoxFit.contain)),
    Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      PQAction(label: s.tr('إنشاء حساب', 'Create Account'), onPressed: () => _navigate(20)),
      const SizedBox(height: 12),
      PQAction(label: s.tr('تسجيل الدخول', 'Sign In'), outlined: true, onPressed: () => _navigate(19)),
      const SizedBox(height: 8),
      TextButton(onPressed: () => _navigate(24), child: Text(s.tr('العب كضيف', 'Play as Guest'))),

      TextButton(onPressed: () => _navigate(40), child: Text(s.tr('خيارات الخصوصية', 'Privacy options'))),
      TextButton(onPressed: () => s.setLanguage(!s.arabic), child: Text(s.arabic ? 'English' : 'العربية')),
    ]),
  ], welcome: true);
  List<String> _homeWorldIds(){
    final ordered=s.worlds.map(obj)
      .where((w)=>w['published']==true && w['id'] is String).toList()
      ..sort((a,b)=>number(a['position']).compareTo(number(b['position'])));
    return ordered.isEmpty
      ?<String>['green_valley']
      :ordered.map((w)=>w['id'] as String).toList();
  }

  String _homeWorldTitle(String id){
    for(final raw in s.worlds) {
      final w=obj(raw);
      if(w['id']==id) {
        final title=localized(w['title'],s.arabic);
        if(title.trim().isNotEmpty)return title;
      }
    }
    return switch(id) {
      'green_valley'=>s.tr('الوادي الأخضر','Green Valley'),
      'snow_land'=>s.tr('أرض الثلج','Snow Land'),
      'desert_ruins'=>s.tr('أطلال الصحراء','Desert Ruins'),
      _=>id.replaceAll('_',' '),
    };
  }

  WorldProgress _progressFor(String id,Map<String,dynamic> data)=>
    WorldProgress.forWorld(s.levels,id,_completedLevelsFor(data),
      confirmed:s.authenticated && data['pictures'] is List);

  Future<void> _openHomeWorldLevels(String worldId) async {
    await _navigate(4,{'world':worldId});
  }

  Future<void> _refreshWorldTask(String id,{bool background=false}) async {
    if(!mounted || !s.authenticated || s.offline ||
       s.worldDownloads.stateFor(id).finished || _offlineTaskLoading.contains(id))return;
    final bearer=s.api.token;
    _offlineTaskLoading.add(id);
    try {
      final result=await s.api.get('offline-downloads/$id/status',background:background);
      if(mounted&&s.api.token==bearer)setState(()=>_offlineTasks[id]=OfflineDownloadTask.fromServer(result));
    }catch(_){/* Unreachable server never creates a local permission. */}
    finally{_offlineTaskLoading.remove(id);}
  }

  Future<void> _downloadWorldContent(String worldId) async {
    // A server-issued one-time ticket must be consumed before any device
    // prefetch starts. Failed/cancelled downloads restart the server's configured task.
    final permit=await s.api.post('offline-downloads/$worldId/consume',{});
    if(permit['accepted']!=true)throw StateError('Offline permit rejected');
    await _refreshWorldTask(worldId); // Already reset to zero on the server.
    final goal=_offlineTasks[worldId]?.required??35;
    await s.worldDownloads.start(worldId,s.levels);
    if(!mounted)return;
    final state=s.worldDownloads.stateFor(worldId);
    if(!state.finished){
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(
        content:Text(s.tr(
          'التحميل ما اكتملش، ومهمة الـ$goal إعلان بدأت من الصفر مرة تانية.',
          'Download incomplete. The $goal-ad task has restarted from zero.'))));
    }else{
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(
        content:Text(s.tr('تم تنزيل ملفات العالم بنجاح.',
          'All world files downloaded successfully.'))));
    }
  }

  Future<void> _watchWorldDownload(String worldId) async {
    if(_offlineTaskBusy.contains(worldId)||!mounted||s.offline||
       !s.authenticated)return;
    _offlineTaskBusy.add(worldId);
    setState((){});
    try{
      await _refreshWorldTask(worldId);
      final task=_offlineTasks[worldId];
      if(task==null || task.id.isEmpty)throw StateError('Offline task unavailable');
      if(s.worldDownloads.stateFor(worldId).finished)return;
      if(task.ready){
        final confirmed=await showDialog<bool>(context:context,builder:(ctx)=>
          AlertDialog(
            title:Text(s.tr('تنزيل العالم الآن','Download world now')),
            content:Text(s.tr(
              'اكتملت مهمة ${task.required} إعلانًا. الزر مفتوح لمحاولة تنزيل واحدة. إذا بدأ التحميل ولم يكتمل، هتبدأ المهمة من الصفر.',
              'All ${task.required} ads are verified. This permits one download attempt. If it is interrupted or fails, the task resets to zero.')),
            actions:[
              TextButton(onPressed:()=>Navigator.pop(ctx,false),
                child:Text(s.tr('إلغاء','Cancel'))),
              FilledButton(onPressed:()=>Navigator.pop(ctx,true),
                child:Text(s.tr('بدء التحميل','Start download'))),
            ]));
        if(confirmed==true && mounted)await _downloadWorldContent(worldId);
        return;
      }
      final yes=await showDialog<bool>(context:context,builder:(ctx)=>
        AlertDialog(
          title:Text(s.tr('مهمة فتح التحميل الأوفلاين',
            'Unlock offline download')),
          content:Text(s.tr(
            'شاهد ${task.required} إعلان مكافأة باختيارك لفتح تنزيل هذا العالم مرة واحدة. المؤكد حتى الآن: ${task.verified}/${task.required}. كل مشاهدة جديدة تحتاج موافقتك، ومش هتتحسب غير بعد تأكيد السيرفر.',
            'Watch ${task.required} rewarded ads voluntarily to unlock a single world download. Verified: ${task.verified}/${task.required}. Every ad is opt-in and counts only after server verification.')),
          actions:[
            TextButton(onPressed:()=>Navigator.pop(ctx,false),
              child:Text(s.tr('إلغاء','Cancel'))),
            FilledButton(onPressed:()=>Navigator.pop(ctx,true),
              child:Text(s.tr('شاهد إعلانًا واحدًا (+1)','Watch one ad (+1)'))),
          ]));
      if(yes!=true||!mounted)return;
      setState(()=>_offlineAdPreparing.add(worldId));
      final reward=await RewardedAdsService(s).showRewarded(
        attemptId:task.id,kind:'offline_download');
      _offlineAdPreparing.remove(worldId);
      if(mounted)setState((){});
      if(reward['test_ad']==true){
        throw StateError('Test advertisements cannot unlock download.');
      }
      if(reward['verification_pending']==true){
        if(mounted)ScaffoldMessenger.of(context).showSnackBar(SnackBar(
          content:Text(s.tr('جارٍ التحقق تلقائيًا من مشاهدة الإعلان.',
            'Verifying this rewarded view automatically.'))));
        final outcome=await RewardedAdsService(s).waitForGrant(
          attemptId:task.id,kind:'offline_download',
          requestId:'${reward['reward_request_id']}',
          isActive:()=>mounted && !s.offline);
        if(outcome['confirmed']!=true){
          if(mounted)ScaffoldMessenger.of(context).showSnackBar(SnackBar(
            content:Text(s.tr(
              'التأكيد لم يصل بعد. تقدم المهمة لا يتغير إلا بعد تأكيد السيرفر.',
              'Confirmation is still pending; progress is never granted locally.'))));
          return;
        }
      }else if(reward['confirmed']!=true){
        throw StateError('Ad view was not verified');
      }
      await _refreshWorldTask(worldId);
      if(mounted){
        final updated=_offlineTasks[worldId];
        ScaffoldMessenger.of(context).showSnackBar(SnackBar(
          content:Text(updated?.ready==true
            ?s.tr('مبروك! زر تحميل العالم اتفتح لمرة واحدة.',
              'Unlocked! One offline download attempt is ready.')
            :s.tr('تم اعتماد الإعلان: ${updated?.verified??0}/${updated?.required??task.required}.',
              'Rewarded view verified: ${updated?.verified??0}/${updated?.required??task.required}.'))));
      }
    }catch(e){
      if(mounted)ScaffoldMessenger.of(context).showSnackBar(SnackBar(
        content:Text(s.tr(
          'تعذر إكمال العملية أو التحقق الآن. التقدم المعتمد محفوظ في السيرفر.',
          'Could not complete or verify now. Confirmed progress remains on the server.'))));
    }finally{
      _offlineTaskBusy.remove(worldId);
      _offlineAdPreparing.remove(worldId);
      if(mounted)setState((){});
    }
  }

  void _onHomeSlide(int index,{required bool fromPicture}){
    final ids=_homeWorldIds();
    if(index<0||index>=ids.length||index==_homeWorldIndex)return;
    setState(()=>_homeWorldIndex=index);
    unawaited(s.chooseWorld(ids[index]));
    unawaited(_refreshWorldTask(ids[index]));
    final other=fromPicture?_homeCollectionPages:_homeScenePages;
    if(other.hasClients)unawaited(other.animateToPage(index,
      duration:const Duration(milliseconds:240),curve:Curves.easeOutCubic));
  }

  /// One independent offline action, sharing the exact visual height of Play.
  /// Numerator and denominator are always live server-derived Flutter text.
  Widget _worldDownloadCta(String id,double scale,{double? visualHeight})=>AnimatedBuilder(
    animation:s.worldDownloads,
    builder:(context,_) {
      final state=s.worldDownloads.stateFor(id);
      final task=_offlineTasks[id];
      final complete=state.finished;
      final unlocked=task?.ready==true;
      final busy=_offlineTaskBusy.contains(id);
      final preparing=_offlineAdPreparing.contains(id);
      final interactive=!complete&&!busy&&!state.running;
      final label=preparing
        ?s.tr('جارٍ تجهيز الإعلان','Preparing ad')
        :state.running?s.tr('جارٍ التحميل','Downloading')
        :complete?s.tr('جاهز أوفلاين','Available offline')
        :state.error=='pack_incomplete'?s.tr('إصلاح ملفات العالم','Repair world files')
        :s.tr('العبها أوفلاين','Play offline');
      return HomeOfflineButton(
        tapKey:ValueKey('download-world-$id'),
        height:visualHeight??76*scale,
        label:label,
        verified:task?.verified??0,
        requiredViews:task?.required??35,
        complete:complete,
        unlocked:unlocked,
        preparing:preparing,
        downloading:state.running,
        downloadPercent:state.percent,
        onPressed:interactive?(){
          if(s.authenticated&&!s.offline){
            if(state.error=='pack_incomplete'){
              unawaited(()async{
                await showPuzzleMessage(context,s.tr(
                  'بعض ملفات العالم المحفوظة ناقصة أو تالفة. سيتم استخدام الملفات السليمة الموجودة، وتطبق شروط التحميل الحالية من السيرفر.',
                  'Some saved world files are missing or damaged. Valid files are reused; current server download requirements still apply.'));
                if(mounted)await _watchWorldDownload(id);
              }());
            }else{unawaited(_watchWorldDownload(id));}
          }else{
            unawaited(showPuzzleMessage(context,s.tr(
              'سجّل الدخول واتصل بالإنترنت لمشاهدة إعلانات المكافأة وفتح اللعب أوفلاين.',
              'Sign in and connect to watch rewarded ads and unlock offline play.')));
          }
        }:null,
      );
    },
  );

  Widget _homeWorldStrip(List<String> ids,Map<String,dynamic> data,double scale)=>
    SizedBox(height:54*scale,child:PageView.builder(
      key:const ValueKey('home-collection-world-carousel'),
      controller:_homeCollectionPages,
      itemCount:ids.length,
      onPageChanged:(index)=>_onHomeSlide(index,fromPicture:false),
      itemBuilder:(context,index) {
        final worldId=ids[index],progress=_progressFor(worldId,data);
        return Container(
          margin:EdgeInsets.symmetric(horizontal:12*scale,vertical:4*scale),
          decoration:BoxDecoration(
            gradient:const LinearGradient(colors:[Color(0xFF542181),Color(0xFF211344)]),
            borderRadius:BorderRadius.circular(15),
            border:Border.all(color:PQColors.gold.withValues(alpha:.75))),
          child:Material(color:Colors.transparent,child:InkWell(
            key:ValueKey('home-collection-open-$worldId'),
            borderRadius:BorderRadius.circular(15),
            onTap:()=>unawaited(_navigate(9)),
            child:Padding(
              padding:EdgeInsets.symmetric(horizontal:12*scale),
              child:Row(children:[
                Image.asset('assets/design/art/rewards/treasure_chest.png',
                  width:34*scale,height:34*scale,fit:BoxFit.contain),
                SizedBox(width:7*scale),
                Expanded(child:Text(s.tr('المكافأة القادمة','Next reward'),
                  maxLines:1,overflow:TextOverflow.ellipsis,
                  style:TextStyle(fontSize:12*scale,fontWeight:FontWeight.w800))),
                Icon(Icons.extension_rounded,color:PQColors.gold,size:18*scale),
                SizedBox(width:5*scale),
                Text(progress.confirmed
                    ?'${progress.completed}/${progress.total}':'—',
                  textDirection:TextDirection.ltr,
                  style:TextStyle(fontSize:14*scale,color:PQColors.gold,
                    fontWeight:FontWeight.w900)),
                if(ids.length>1)...[
                  SizedBox(width:6*scale),
                  Text('${index+1}/${ids.length}',textDirection:TextDirection.ltr,
                    style:TextStyle(fontSize:10*scale,color:PQColors.muted)),
                ],
              ]),
            ),
          )),
        );
      },
    ));

  /// The panorama and the collection strip swipe in sync; home never scrolls
  /// vertically. The server's published world set defines selectable pages.
  Widget _homeScreen()=>LayoutBuilder(builder:(context,space){
    final scale=(space.maxHeight/844).clamp(.63,1.0).toDouble();
    final ids=_homeWorldIds();
    final active=ids[_homeWorldIndex.clamp(0,ids.length-1)];
    final future=s.authenticated&&!s.offline
      ?_queries.putIfAbsent('collections',()=>s.fetch('collections','collections'))
      :null;
    return FutureBuilder<Map<String,dynamic>>(future:future,builder:(context,snapshot){
      final data=s.authenticated
        ?(snapshot.data??s.cached('collections')):<String,dynamic>{};
      return Column(children:[
        Padding(padding:EdgeInsets.symmetric(horizontal:12*scale),child:_homeHeader(scale)),
        SizedBox(height:math.max(17,22*scale),
          child:_recentActivityTicker(scale)),
        SizedBox(height:5*scale),
        Padding(padding:EdgeInsets.symmetric(horizontal:12*scale),
          child:_villageProgress(scale,active,_progressFor(active,data))),
        SizedBox(height:5*scale),
        Expanded(child:LayoutBuilder(builder:(context,area)=>PageView.builder(
          key:const ValueKey('home-world-carousel'),
          controller:_homeScenePages,
          itemCount:ids.length,
          onPageChanged:(index)=>_onHomeSlide(index,fromPicture:true),
          itemBuilder:(context,index){
            final worldId=ids[index];
            final progress=_progressFor(worldId,data);
            return Semantics(
              button:true,
              label:_homeWorldTitle(worldId)+' · '+
                (progress.confirmed?'${progress.percent}%':'—')+' · '+
                s.tr('افتح المراحل','Open stages'),
              child:InkWell(
                key:ValueKey('home-open-world-$worldId'),
                onTap:()=>unawaited(_openHomeWorldLevels(worldId)),
                child:ClipRect(child:WorldImageReveal(
                  percent:progress.percent,
                  // A single panorama, with the confirmed portion completely lit.
                  child:IgnorePointer(child:_villageScene(area.maxHeight,
                    worldId:worldId))))));
          },
        ))),
        // Independent fantasy actions: identical measured height, distinct taps.
        SizedBox(height:math.max(48.0,76*scale),
          child:Padding(
            padding:EdgeInsets.symmetric(horizontal:12*scale),
            child:LayoutBuilder(builder:(context,buttonBounds){
              final actionHeight=buttonBounds.maxHeight;
              return Row(children:[
                Expanded(child:HomePlayButton(
                  height:actionHeight,
                  label:s.tr('العب','Play'),
                  onPressed:()=>unawaited(_openHomeWorldLevels(active)))),
                SizedBox(width:10*scale),
                Expanded(child:_worldDownloadCta(
                  active,scale,visualHeight:actionHeight)),
              ]);
            }),
          ),
        ),
        _homeWorldStrip(ids,data,scale),
        if(s.offline)Padding(padding:EdgeInsets.only(bottom:2*scale),
          child:Text(s.tr('اللعب المحلي متاح — المكافآت تتطلب الاتصال',
              'Local play available — rewards require internet'),
            maxLines:1,overflow:TextOverflow.ellipsis,
            style:TextStyle(color:PQColors.muted,fontSize:10*scale))),
        // QA controls are explicitly tapped; do not autoplay test ads.
        if(RewardedAdsService.canPreviewTestAd)
          SizedBox(height:32*scale,child:Row(children:[
            Expanded(child:TextButton.icon(
              onPressed:()=>_perform(RewardedAdsService.previewTestAd),
              icon:const Icon(Icons.ondemand_video,size:15),
              label:Text(s.tr('مكافأة Test','Reward test'),maxLines:1))),
            Expanded(child:TextButton.icon(
              onPressed:()=>_perform(RewardedAdsService.previewTestInterstitial),
              icon:const Icon(Icons.play_circle_outline,size:15),
              label:Text(s.tr('فاصل Test','Interstitial test'),maxLines:1))),
          ])),
      ]);
    });
  });
  Widget _recentActivityTicker(double scale){
    final fresh=_recentPublicVerified!=null&&DateTime.now().difference(_recentPublicVerified!)<Duration(seconds:s.activityRefreshSeconds*2);
    final event=fresh?_recentPublicEvent:<String,dynamic>{};
    final kind='${event['type']??''}';
    final title=switch(kind){
      'level'=>s.tr('أكمل مرحلة جديدة','completed a new stage'),
      'mission'=>s.tr('حصل على مكافأة مهمة','claimed a mission reward'),
      'daily'=>s.tr('جمع مكافأة اليوم','claimed today’s reward'),
      _=>'',
    };
    final message=event.isNotEmpty&&title.isNotEmpty
      ?'✦ ${event['player_name']} · $title ✦'
      :s.offline?s.tr('أنت تلعب بدون إنترنت','You are playing offline')
      :s.tr('✦ أخبار اللاعبين على السيرفر ✦','✦ Server-wide player activity ✦');
    return Container(
      clipBehavior:Clip.hardEdge,
      decoration:BoxDecoration(color:PQColors.gold.withValues(alpha:.12),
        borderRadius:BorderRadius.circular(9)),
      child:AnimatedSlide(offset:s.reduceMotion?Offset.zero:Offset(_marqueeLeft?-.18:.18,0),
        duration:s.reduceMotion?Duration.zero:const Duration(seconds:6),
        curve:Curves.linear,
        child:Center(child:Text(message,maxLines:1,overflow:TextOverflow.ellipsis,
          style:TextStyle(color:PQColors.gold,fontSize:math.max(9,10*scale),fontWeight:FontWeight.bold)))),
    );
  }
  Widget _homeHeader(double scale){
    final avatar='${s.player['avatar']??''}';
    final avatarPath=avatar.isNotEmpty&&RegExp(r'^[a-z0-9_]+$').hasMatch(avatar)
      ?'assets/design/art/characters/avatars/$avatar.png'
      :'assets/design/art/characters/hero_avatar.png';
    return SizedBox(height:64*scale,child:Directionality(textDirection:TextDirection.ltr,child:Row(children:[
      Semantics(button:true,label:s.tr('حسابي','My account'),child:InkWell(
        onTap:()=>_navigate(26),borderRadius:BorderRadius.circular(32),
        child:Stack(clipBehavior:Clip.none,children:[
          Container(
          padding:const EdgeInsets.all(3),
          decoration:BoxDecoration(shape:BoxShape.circle,
            border:Border.all(width:3,color:(s.offline||s.offlineGuest||s.serverReachable==false)
              ?const Color(0xFFE53935)
              :s.serverReachable==null?const Color(0xFFFFA726):const Color(0xFF22D653))),
          child:ClipOval(child:Image.asset(avatarPath,
            width:52*scale,height:52*scale,fit:BoxFit.cover,
            errorBuilder:(context,error,stack)=>Image.asset(
              'assets/design/art/characters/hero_avatar.png',
              width:52*scale,height:52*scale,fit:BoxFit.cover)))),
          if(s.authenticated &&
              arr(s.cached('collections')['achievements']).contains('crown_10_coins'))
            Positioned(top:-9,right:-6,child:Text('👑',
              style:TextStyle(fontSize:24*scale,
                shadows:const [Shadow(color:Colors.black87,blurRadius:4)]))),
        ]),
      )),
      SizedBox(width:8*scale),Expanded(child:Column(
        mainAxisAlignment:MainAxisAlignment.center,
        crossAxisAlignment:CrossAxisAlignment.start,
        children:[
          Text(s.displayName,maxLines:1,overflow:TextOverflow.ellipsis,
            style:Theme.of(context).textTheme.titleSmall?.copyWith(
              fontWeight:FontWeight.w900)),
          if(number(s.player['level'])>0)
            Text('Lv. ${number(s.player['level'])}',textDirection:TextDirection.ltr,
              style:TextStyle(color:PQColors.gold,fontSize:11*scale,
                fontWeight:FontWeight.w800)),
        ],
      )),
      _languageIcon(),
      IconButton(
        key:const ValueKey('home-ranking-button'),
        onPressed:()=>unawaited(_navigate(10)),
        padding:EdgeInsets.zero,
        constraints:const BoxConstraints.tightFor(width:32,height:38),
        tooltip:s.tr('الترتيب الأسبوعي','Weekly leaderboard'),
        icon:Icon(Icons.emoji_events_rounded,color:PQColors.gold,size:23*scale)),
      SizedBox(width:3*scale),Container(width:146*scale,height:64*scale,padding:EdgeInsets.symmetric(horizontal:10*scale,vertical:5*scale),
        decoration: BoxDecoration(color: PQColors.background.withValues(alpha: .52),
          borderRadius: BorderRadius.circular(20)),
        child:Column(mainAxisAlignment:MainAxisAlignment.spaceEvenly,children:[
          _homeBalance('coin',s.tr('العملات','Coins'),s.authenticated?s.coins:null,scale),
          Divider(height:1,color:PQColors.muted.withValues(alpha:.2)),
          _homeBalance('hint',s.tr('التلميحات','Hints'),s.authenticated?s.hints:null,scale),
        ])),
    ])));
  }
  Widget _homeBalance(String icon,String label,int? amount,double scale)=>Row(children:[
    Image.asset('assets/design/art/rewards/${icon=='coin'?'coins_stack':'hint_bulb'}.png',
      width:24*scale,height:24*scale,fit:BoxFit.contain,excludeFromSemantics:true),
    SizedBox(width:7*scale),Expanded(child:Text(label,maxLines:1,overflow:TextOverflow.ellipsis,
      style:TextStyle(fontSize:11*scale,color:PQColors.muted))),
    RewardShine(gold:true,enabled:!s.reduceMotion && !MediaQuery.disableAnimationsOf(context),
      child:Text(amount?.toString()??'—',style:TextStyle(fontSize:14*scale,
        fontWeight:FontWeight.w700,color:PQColors.gold,
        shadows:const [Shadow(color:Color(0x66FFBB31),blurRadius:6)]))),
  ]);
  Future<void> _chooseVillageOutsidePicture() async {
    final scenes=s.villagesForWorld(s.selectedWorldId);
    if(scenes.length<2)return;
    final selection=await showModalBottomSheet<String>(
      context:context,builder:(ctx)=>SafeArea(
        child:ListView(shrinkWrap:true,children:[
          for(final scene in scenes)
            ListTile(
              title:Text(localized(scene['title'],s.arabic)),
              selected:scene['id']==s.selectedVillageId,
              onTap:()=>Navigator.pop(ctx,scene['id'] as String),
            ),
        ]),
      ),
    );
    if(selection!=null){
      await s.chooseVillage(selection);
      if(mounted)setState((){});
    }
  }

  Widget _villageScene(double height,{String? worldId})=>FutureBuilder<Map<String,dynamic>>(
    future:s.authenticated&&!s.offline?_queries.putIfAbsent('village',()=>s.fetch('village','village')):null,
    builder:(context,snapshot){
      final live=obj(snapshot.data).isNotEmpty?obj(snapshot.data):s.cached('village');
      final buildings=arr(live['buildings']);
      final currentWorld=worldId??s.selectedWorldId;
      final scenes=s.villagesForWorld(currentWorld);
      if(scenes.isNotEmpty){
        final selected=scenes.where((e)=>e['id']==s.selectedVillageId).toList();
        // The dashboard's restoration map is the primary scene by default.
        // Preserve an explicit per-world village choice if the player made one.
        final scene=selected.isNotEmpty?selected.first:scenes.firstWhere(
          (v)=>obj(v['payload'])['mode']=='restoration_map',
          orElse:()=>scenes.first);
        return SizedBox(height:height,width:double.infinity,
          child:PublishedVillageScene(
            scene:scene,scenes:scenes,assets:s.publishedStudioAssets,
            showSceneSelector:false,
            buildings:buildings,
            worldBackgroundAssetId:(
              _publishedWorldArt(currentWorld)['background_asset_id']??
              _publishedWorldArt(currentWorld)['cover_asset_id']??'').toString(),
            restoration:obj(obj(live['restoration'])[scene['id']]),
            onRestore:s.offline?null:(zoneId){
              final sceneId=(scene['id']??'').toString();
              unawaited(_perform(() async {
                await s.mutate('village/scenes/'+sceneId+'/restore',
                  {'zone_id':zoneId});
                _queries.remove('village');
              }));
            },
            onSelect:(id){unawaited(s.chooseVillage(id));setState((){});},
            onBuildingTap:(buildingId)=>_navigate(32,{'building':buildingId}),
          ));
      }
      // Do not show Green Valley's village on Snow Land or another world.
      // Without a published village_scene, only show this world's artwork.
      if(currentWorld!='green_valley'){
        final worldId=currentWorld;
        final artwork=_publishedWorldArt(worldId);
        final background=(artwork['background_asset_id']??
          artwork['cover_asset_id']??'').toString();
        final bundledWorld=switch(worldId){
          'snow_land'=>'snow_land',
          'desert_ruins'=>'desert_city',
          _=>'',
        };
        return ClipRRect(
          key:ValueKey('village-world-map-$worldId'),
          borderRadius:BorderRadius.circular(18),
          // Never paint labels across a world image, even before its
          // restoration_map is published. Status remains in the dashboard.
          child:_verifiedStudioArtwork(background,
            fallback:bundledWorld.isEmpty
              ?const ColoredBox(color:Color(0xFF263C62))
              :Image.asset('assets/design/art/worlds/$bundledWorld.png',
                fit:BoxFit.cover,
                errorBuilder:(_,__,___)=>const ColoredBox(
                  color:Color(0xFF263C62))),
            fit:BoxFit.cover),
        );
      }
      final cottage=_buildingStage(buildings,'cottage'),windmill=_buildingStage(buildings,'windmill');
      return LayoutBuilder(builder:(context,c)=>Container(height:height,width:double.infinity,
        clipBehavior:Clip.antiAlias,
        decoration: const BoxDecoration(color: PQColors.background),
        child:LayoutBuilder(builder:(context,scene){
          const sourceWidth = 941.0;
          const sourceHeight = 1672.0;
          const cropFraction = .55;
          final cropHeight = sourceHeight * cropFraction;
          final factor = math.max(scene.maxWidth / sourceWidth, scene.maxHeight / cropHeight);
          final w = sourceWidth * factor;
          final h = cropHeight * factor;
          final left = (scene.maxWidth - w) / 2;
          final top = (scene.maxHeight - h) * .34;
          return Stack(children:[
            Positioned(left: left, top: top, width: w, height: h,
              child: ClipRect(child: Stack(children: [
                Positioned(left: 0, bottom: 0, width: w, height: sourceHeight * factor,
                  child: Image.asset('assets/design/art/backgrounds/village_clean.png', fit: BoxFit.fill,
                    cacheWidth: (w * MediaQuery.devicePixelRatioOf(context)).ceil())),
                Positioned(left: 0, bottom: 0, width: w, height: sourceHeight * factor,
                  child: WaterfallMotion(enabled: !s.reduceMotion &&
                    !MediaQuery.disableAnimationsOf(context))),
              ]))),
            if (buildings.isNotEmpty) _buildingSprite(id:'cottage',stage:cottage,x:left+.72*w,y:top+.55*h,
              size:.46*w,onTap:()=>_navigate(32,{'building':'cottage'})),
            if (buildings.isNotEmpty) _buildingSprite(id:'windmill',stage:windmill,x:left+.20*w,y:top+.43*h,
              size:.33*w,onTap:()=>_navigate(32,{'building':'windmill'})),
            const Positioned.fill(child: IgnorePointer(child: DecoratedBox(
              decoration: BoxDecoration(gradient: LinearGradient(
                begin: Alignment.topCenter, end: Alignment.bottomCenter,
                colors: [PQColors.background, Colors.transparent,
                  Colors.transparent, PQColors.background],
                stops: [0, .08, .85, 1],
              )),
            ))),
          ]);
        }),
      ));
    },
  );
  int _buildingStage(List<dynamic> buildings,String id){
    for(final raw in buildings){final building=obj(raw);if(building['id']==id)return number(building['stage']).clamp(0,4).toInt();}
    return 0;
  }
  Widget _buildingSprite({required String id,required int stage,required double x,
    required double y,required double size,required VoidCallback onTap})=>Positioned(
      left:x-size/2,top:y-size*.9,width:size,height:size,
      child:Semantics(button:true,label:s.tr(id=='cottage'?'المنزل':'المطحنة',id=='cottage'?'Cottage':'Windmill'),
        child:GestureDetector(behavior:HitTestBehavior.opaque,onTap:onTap,child:Image.asset(
          'assets/design/art/buildings/stages/${id}_stage_$stage.png',fit:BoxFit.contain,
          errorBuilder:(context,error,stack)=>Image.asset(
            'assets/design/art/buildings/stages/${id}_stage_0.png',fit:BoxFit.contain)))));
  Set<Object?> _completedLevelsFor(Map<String, dynamic>? data) =>
      arr(obj(data)['pictures']).map((entry) => obj(entry)['level_id']).toSet();

  Widget _villageProgress(double scale,String id,WorldProgress progress){
    return Container(
      height:100*scale,
      padding:EdgeInsets.symmetric(horizontal:13*scale,vertical:6*scale),
      decoration:BoxDecoration(
        gradient:const LinearGradient(colors:[
          Color(0xFF7044CF),Color(0xFF30196E),Color(0xFF4C267C)]),
        borderRadius:BorderRadius.circular(18),
        border:Border.all(color:const Color(0xFFAE86F1),width:1.5)),
      child:Row(children:[
        Expanded(child:Column(
          mainAxisAlignment:MainAxisAlignment.center,
          crossAxisAlignment:CrossAxisAlignment.stretch,children:[
            Text(_homeWorldTitle(id),key:const ValueKey('home-current-world-title'),
              maxLines:1,overflow:TextOverflow.ellipsis,
              style:TextStyle(fontSize:23*scale,fontWeight:FontWeight.w700)),
            SizedBox(height:5*scale),
            Row(children:[
              Expanded(child:ClipRRect(
                borderRadius:BorderRadius.circular(8),
                child:LinearProgressIndicator(
                  value:progress.confirmed&&progress.total>0
                    ?progress.completed/progress.total:0,
                  minHeight:9*scale,backgroundColor:PQColors.background,
                  valueColor:const AlwaysStoppedAnimation<Color>(PQColors.gold)))),
              SizedBox(width:8*scale),
              Text(progress.confirmed?'${progress.percent}%':'—',
                key:const ValueKey('home-world-progress-percent'),
                textDirection:TextDirection.ltr,
                style:TextStyle(fontSize:16*scale,fontWeight:FontWeight.w700)),
            ]),
            SizedBox(height:3*scale),
            Text(progress.confirmed
              ?s.tr('${progress.completed} من ${progress.total} مرحلة',
                '${progress.completed} of ${progress.total} stages')
              :s.tr('بانتظار مزامنة التقدم','Awaiting progress sync'),
              maxLines:1,overflow:TextOverflow.ellipsis,
              style:TextStyle(color:PQColors.white,fontSize:11*scale)),
          ])),
        if(s.villagesForWorld(id).length>1)IconButton(
          key:const ValueKey('choose-village-outside-picture'),
          tooltip:s.tr('اختيار القرية','Choose village'),
          onPressed:_chooseVillageOutsidePicture,
          icon:const Icon(Icons.holiday_village_outlined,color:Colors.white)),
        Column(mainAxisAlignment:MainAxisAlignment.center,children:[
          RewardShine(enabled:!s.reduceMotion && !MediaQuery.disableAnimationsOf(context),
            child:Image.asset('assets/design/art/rewards/treasure_chest.png',
              width:52*scale,height:52*scale,fit:BoxFit.contain,
              excludeFromSemantics:true)),
          Text(s.tr('الجائزة التالية','Next prize'),maxLines:1,
            style:TextStyle(color:PQColors.gold,fontSize:10*scale,
              fontWeight:FontWeight.w800)),
        ]),
      ]),
    );
  }
  Widget _worldsHeader({String? title}) => Padding(
    padding: const EdgeInsets.fromLTRB(16, 16, 16, 16),
    child: SizedBox(height: 48, child: Stack(children: [
      PositionedDirectional(start: 0, top: 0, bottom: 0,
        child: BackButton(onPressed: () => Navigator.maybePop(context))),
      Positioned.fill(left: 82, right: 82,
        child: Center(child: FittedBox(fit: BoxFit.scaleDown,
          child: Text(title ?? _title(), maxLines: 1, textAlign: TextAlign.center,
            style: Theme.of(context).textTheme.headlineSmall
              ?.copyWith(fontWeight: FontWeight.w700))))),
      PositionedDirectional(end: 0, top: 0, bottom: 0,
        child:Row(mainAxisSize:MainAxisSize.min,children:[
          _languageIcon(),
          if(s.authenticated) _villageHomeButton(),
        ])),
    ])),
  );

  Map<String,dynamic> _publishedWorldArt(String worldId) {
    for(final doc in arr(s.catalogData['studio_content']).map(obj)){
      if(doc['kind']=='world_art' && doc['world_id']==worldId)
        return obj(doc['payload']);
    }
    return const {};
  }
  String _publishedLevelImage(String levelId) {
    for(final doc in arr(s.catalogData['studio_content']).map(obj)){
      if(doc['kind']=='level_art'){
        final payload=obj(doc['payload']);
        if(payload['level_id']==levelId)return (payload['image_asset_id']??'').toString();
      }
    }
    return '';
  }
  /// Images are accepted only from published catalog entries and verified
  /// against their pinned SHA-256; offline cache is display-only.
  Widget _verifiedStudioArtwork(String id,{
    required Widget fallback,BoxFit fit=BoxFit.cover,
  }) {
    if(id.isEmpty)return fallback;
    final entry=obj(s.publishedStudioAssets[id]);
    final bundled=id.startsWith('bundled/');
    final local=bundled?Image.asset('assets/${id.substring('bundled/'.length)}',
      fit:fit,errorBuilder:(_,__,___)=>fallback):fallback;
    if(entry.isEmpty)return local;
    final digest=(entry['sha256']??'').toString();
    if(digest.isEmpty)return local;
    final future=_shopArtLoads.putIfAbsent(digest,()=>_shopArtStore.fileFor(entry));
    return FutureBuilder<File?>(future:future,builder:(context,snapshot){
      final file=snapshot.data;
      return file==null?local:Image.file(file,fit:fit,
        errorBuilder:(_,__,___)=>local);
    });
  }
  Widget _worlds() {
    final catalog={for(final raw in s.worlds)
      obj(raw)['id']:obj(raw)};
    final fallbackCategories=[
      {'id':'nature','title':{'ar':'الطبيعة والحدائق','en':'Nature & Gardens'}},
      {'id':'winter','title':{'ar':'الثلوج والشتاء','en':'Snow & Winter'}},
      {'id':'deserts','title':{'ar':'الصحاري والآثار','en':'Deserts & Wonders'}},
      {'id':'magic','title':{'ar':'الممالك السحرية','en':'Magic Kingdoms'}},
      {'id':'oceans','title':{'ar':'المحيطات والجزر','en':'Oceans & Islands'}},
      {'id':'cities','title':{'ar':'المدن والمغامرات','en':'Cities & Adventures'}},
    ];
    final categories=arr(s.catalogData['categories']).isNotEmpty
      ?arr(s.catalogData['categories']).map(obj).toList()
      :fallbackCategories;
    final defaults=[
      ('green_valley','green_valley',
        s.tr('الوادي الأخضر','Green Valley'),PQColors.purple),
      ('snow_land','snow_land',
        s.tr('أرض الثلج','Snow Land'),const Color(0xFF8FBFFF)),
      ('desert_ruins','desert_city',
        s.tr('أطلال الصحراء','Desert Ruins'),const Color(0xFFF7AA70)),
    ];
    final ordered=s.worlds.map(obj).toList()
      ..sort((a,b)=>number(a['position']).compareTo(number(b['position'])));
    final ids=ordered.isEmpty
      ?defaults.map((d)=>d.$1).toList()
      :<String>[
          for(final world in ordered)
            if(world['id'] is String&&(world['published']==true||
                defaults.any((d)=>d.$1==world['id'])))
              world['id'] as String,
          for(final d in defaults)
            if(!ordered.any((w)=>w['id']==d.$1))d.$1,
        ];
    final cards=[
      for(final worldId in ids)
        if(defaults.any((d)=>d.$1==worldId))
          defaults.firstWhere((d)=>d.$1==worldId)
        else
          (worldId,'__dynamic__',
            localized(obj(catalog[worldId])['title'],s.arabic),PQColors.purple),
    ];
    String categoryFor(String worldId){
      final published='${obj(catalog[worldId])['category_id']??''}';
      if(published.isNotEmpty)return published;
      if(worldId=='green_valley')return 'nature';
      if(worldId=='snow_land')return 'winter';
      if(worldId=='desert_ruins')return 'deserts';
      return 'magic';
    }
    return SingleChildScrollView(
      key:const PageStorageKey('worlds-categories-grid'),
      padding:const EdgeInsets.fromLTRB(12,10,12,24),
      child:Column(children:[
        for(var offset=0;offset<categories.length;offset+=2)
          Padding(padding:const EdgeInsets.only(bottom:12),child:Row(
            crossAxisAlignment:CrossAxisAlignment.start,children:[
              for(var i=offset;i<offset+2;i++)...[
                if(i>offset)const SizedBox(width:10),
                Expanded(child:i>=categories.length?const SizedBox():
                  _worldCategoryTile(categories[i],
                    cards.where((card)=>categoryFor(card.$1)==
                      '${categories[i]['id']}').toList(),catalog)),
              ],
            ])),
      ]),
    );
  }

  Widget _worldCategoryTile(Map<String,dynamic> category,
      List<(String,String,String,Color)> worlds,
      Map<dynamic,dynamic> catalog){
    final image=obj(category['image']);
    final title=localized(category['title'],s.arabic);
    final photo=_CachedCategoryArtwork(key:ValueKey(image['sha256']??category['id']),entry:image);
    return Semantics(button:worlds.isNotEmpty,label:'$title • ${worlds.length}',
      child:InkWell(
        key:ValueKey('world-category-${category['id']}'),
        borderRadius:BorderRadius.circular(16),
        onTap:worlds.isEmpty?null:(){
          showModalBottomSheet<void>(context:context,isScrollControlled:true,
            showDragHandle:true,builder:(sheet)=>FractionallySizedBox(
              heightFactor:.85,child:SafeArea(child:ListView(
                padding:const EdgeInsets.all(14),children:[
                  Text(title,textAlign:TextAlign.center,
                    style:Theme.of(sheet).textTheme.titleLarge),
                  const SizedBox(height:10),
                  for(final world in worlds)
                    Padding(padding:const EdgeInsets.only(bottom:12),
                      child:_worldCard(world.$1,world.$2,world.$3,world.$4,
                        catalog[world.$1] is Map?obj(catalog[world.$1]):null)),
                ]))));
        },
        child:Container(
          padding:const EdgeInsets.all(9),
          decoration:BoxDecoration(
            color:PQColors.surface,
            border:Border.all(color:PQColors.gold.withValues(alpha:.55)),
            borderRadius:BorderRadius.circular(16)),
          child:Column(children:[
            AspectRatio(aspectRatio:1.45,
              child:ClipRRect(borderRadius:BorderRadius.circular(11),
                child:photo)),
            const SizedBox(height:6),
            Text(title,textAlign:TextAlign.center,maxLines:2,
              overflow:TextOverflow.ellipsis,
              style:const TextStyle(fontSize:13,fontWeight:FontWeight.bold,
                color:PQColors.gold)),
            const SizedBox(height:4),
            Text('${worlds.length} ${s.tr('عوالم','worlds')}',
              style:const TextStyle(fontSize:10,color:PQColors.muted)),
            if(worlds.isNotEmpty)
              Text(worlds.map((w)=>w.$3).join('، '),
                maxLines:2,overflow:TextOverflow.ellipsis,
                textAlign:TextAlign.center,
                style:const TextStyle(fontSize:10)),
          ]),
        ),
      ),
    );
  }

  Widget _worldCard(String worldId, String art, String fallback, Color accent,
      Map<String, dynamic>? world) {
    final levels = s.levels.where((level) => level.worldId == worldId && level.published).toList();
    final published = world == null ? worldId == 'green_valley' : world['published'] == true;
    final available = published && levels.any((level) => level.unlocked);
    // A published world is always browseable; only the server may unlock
    // individual playable stages. Never gate on another world's completion.
    final visibleOpen=published;
    final title = world == null ? fallback : localized(world['title'], s.arabic);
    final first=obj(world?['first_level']);
    final firstTitle=first.isEmpty?'':localized(first['title'],s.arabic);
    final requirement=published && levels.isEmpty
      ?(s.offline||s.catalogData.isEmpty||number(world?['playable_level_count'])>0
        ?s.tr('تعذر عرض المراحل الآن','Stages temporarily unavailable')
        :s.tr('المراحل قيد التجهيز · ${first['display_code']??'—'} · $firstTitle',
            'Stages coming soon · ${first['display_code']??'—'} · $firstTitle'))
      :published
        ?s.tr('اختر مرحلة من هذا العالم', 'Choose a stage from this world')
        :s.tr('بانتظار نشر العالم ومراحله', 'Awaiting published world content');
    return Container(
      decoration: PQWorldCardLighting.outer(accent, available: visibleOpen),
      child: Material(
        shape: RoundedRectangleBorder(borderRadius: PQWorldCardLighting.radius,
          side: PQWorldCardLighting.rim(accent, available: visibleOpen)),
        clipBehavior: Clip.antiAlias,
        child: InkWell(
          onTap: visibleOpen ? ()=>_openHomeWorldLevels(worldId) : null,
          child: Stack(children: [
            Positioned.fill(child: ColorFiltered(
              colorFilter:ColorFilter.mode(
                PQWorldCardLighting.artworkTint(available: visibleOpen)??Colors.white,
                BlendMode.modulate),
              child:_verifiedStudioArtwork(
                (_publishedWorldArt(worldId)['cover_asset_id']??
                  _publishedWorldArt(worldId)['background_asset_id']??'').toString(),
                fallback:art=='__dynamic__'
                  ?const ColoredBox(color:Color(0xFF263C62),
                      child:Center(child:Icon(Icons.public_rounded,
                        color:Colors.white70,size:44)))
                  :Image.asset('assets/design/art/worlds/$art.png',
                      fit:BoxFit.cover,excludeFromSemantics:true),
                fit:BoxFit.cover))),
            Positioned.fill(child: IgnorePointer(child: DecoratedBox(
              decoration: BoxDecoration(
                gradient: PQWorldCardLighting.scrim(available: visibleOpen)),
            ))),
            ConstrainedBox(constraints: BoxConstraints(minHeight: visibleOpen ? 172 : 146),
              child: Align(alignment: Alignment.bottomCenter,
                child: Padding(padding: const EdgeInsets.all(16),
                  child: Row(crossAxisAlignment: CrossAxisAlignment.end, children: [
                    Expanded(child: Column(crossAxisAlignment: CrossAxisAlignment.start,
                      mainAxisSize: MainAxisSize.min, children: [
                        Text(title, style: TextStyle(fontSize: 23, fontWeight: FontWeight.bold,
                          color: visibleOpen ? PQColors.white : PQColors.muted,
                          shadows: visibleOpen ? const [
                            Shadow(color: Color(0xFF422164), blurRadius: 7),
                            Shadow(color: Color(0xAAFFBB31), blurRadius: 12),
                          ] : const [])),
                        if (available)
                          _worldStars(levels)
                        else Text(requirement),
                      ])),
                    if (!visibleOpen) Padding(
                      padding: const EdgeInsetsDirectional.only(start: 10),
                      child: CircleAvatar(radius: 23, backgroundColor: const Color(0xC0131030),
                        child: Image.asset('assets/design/ui/icons/lock.png',
                          width: 25, height: 25, excludeFromSemantics: true)),
                    ),
                  ]),
                ),
              ),
            ),
          ]),
        ),
      ),
    );
  }
  Widget _worldStars(List<LevelSpec> levels) {
    final levelIds = levels.map((level) => level.id).toSet();
    return FutureBuilder<Map<String, dynamic>>(
      future: s.authenticated && !s.offline
          ? _queries.putIfAbsent('collections', () => s.fetch('collections','collections'))
          : null,
      builder: (context, snapshot) {
        final stars = arr(obj(snapshot.data)['pictures']).map(obj)
            .where((entry) => levelIds.contains(entry['level_id']))
            .fold<int>(0, (sum, entry) => sum + number(entry['best_stars']));
        return Row(mainAxisSize: MainAxisSize.min, children: [
          Image.asset('assets/design/ui/icons/star_gold.png', width: 22, height: 22,
            excludeFromSemantics: true),
          const SizedBox(width: 6),
          Text(snapshot.hasData ? '$stars / ${levels.length * 3}' : '—',
            textDirection: TextDirection.ltr,
            style: const TextStyle(fontWeight: FontWeight.w700)),
        ]);
      },
    );
  }
  String get _levelWorldId => '${widget.extra['world'] ?? 'green_valley'}';

  String get _levelWorldName {
    for (final entry in s.worlds) {
      final world = obj(entry);
      if (world['id'] == _levelWorldId) return localized(world['title'], s.arabic);
    }
    return switch (_levelWorldId) {
      'snow_land' => s.tr('أرض الثلج', 'Snow Land'),
      'desert_ruins' => s.tr('أطلال الصحراء', 'Desert Ruins'),
      _ => s.tr('الوادي الأخضر', 'Green Valley'),
    };
  }

  Widget _levels() {
    final levels = s.levels.where((level) => level.worldId == _levelWorldId && level.published).toList();
    if(levels.isEmpty){
      final world=s.worlds.map(obj).where((row)=>row['id']==_levelWorldId).toList();
      final first=world.isNotEmpty?obj(world.first['first_level']):<String,dynamic>{};
      final name=first.isEmpty?'':localized(first['title'],s.arabic);
      final uncertain=s.offline||s.catalogData.isEmpty||(world.isNotEmpty&&number(world.first['playable_level_count'])>0);
      final description=uncertain?s.tr('تعذر تحميل المراحل حاليًا. سيتم التحديث عند عودة الاتصال.','Stages are temporarily unavailable. The catalog will refresh on reconnect.'):s.tr(
        'العالم مفتوح للعرض. المرحلة الأولى: ${first['display_code']??'—'} · $name. '
        'ستصبح متاحة للعب بعد اعتماد حزمة البازل من لوحة الإدارة.',
        'World is open for preview. First stage: ${first['display_code']??'—'} · $name. '
        'Puzzle play becomes available only after an approved puzzle ZIP is published.');
      return Stack(children:[
        Positioned.fill(child:_verifiedStudioArtwork(
          (_publishedWorldArt(_levelWorldId)['background_asset_id']??'').toString(),
          fallback:Image.asset('assets/design/art/worlds/floating_island.png',
            fit:BoxFit.cover),fit:BoxFit.cover)),
        Positioned.fill(child:ColoredBox(color:PQColors.background.withValues(alpha:.74))),
        Center(child:Padding(padding:const EdgeInsets.all(24),
          child:Text(description,textAlign:TextAlign.center,
            style:Theme.of(context).textTheme.titleMedium))),
      ]);
    }
    const perPage = 16;
    final pages = (levels.length / perPage).ceil();
    final page = math.min(_levelPage, pages - 1);
    final art = switch (_levelWorldId) {
      'snow_land' => 'snow_land',
      'desert_ruins' => 'desert_city',
      _ => 'green_valley',
    };
    return FutureBuilder<Map<String, dynamic>>(
      future: s.authenticated && !s.offline ? _queries.putIfAbsent('collections', () => s.fetch('collections','collections')) : null,
      builder: (context, snapshot) {
        final ratings = {
          for (final item in arr(obj(snapshot.data)['pictures']).map(obj))
            item['level_id']: number(item['best_stars']).clamp(0, 3).toInt(),
        };
        final earned = levels.fold<int>(0, (sum, level) => sum + (ratings[level.id] ?? 0));
        final maximum = levels.length * 3;
        return _scroll(_stack([
          ClipRRect(
            borderRadius: BorderRadius.circular(18),
            child: Stack(children: [
              Positioned.fill(child:_verifiedStudioArtwork(
                (_publishedWorldArt(_levelWorldId)['background_asset_id']??'').toString(),
                fallback:Image.asset('assets/design/art/worlds/$art.png',
                  fit:BoxFit.cover,excludeFromSemantics:true),
                fit:BoxFit.cover)),
              Positioned.fill(child: DecoratedBox(decoration: BoxDecoration(
                gradient: LinearGradient(begin: Alignment.topCenter, end: Alignment.bottomCenter,
                  colors: [Colors.transparent, PQColors.background.withValues(alpha: .95)]),
              ))),
              Padding(padding: const EdgeInsets.fromLTRB(16, 60, 12, 12),
                child: Row(textDirection: TextDirection.ltr, children: [
                  Expanded(child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                    Row(textDirection: TextDirection.ltr, children: [
                      _levelRatingStar(25, earned: true),
                      const SizedBox(width: 8),
                      Text(snapshot.hasData ? '$earned / $maximum' : '— / $maximum',
                        textDirection: TextDirection.ltr,
                        style: const TextStyle(fontSize: 22, fontWeight: FontWeight.bold)),
                    ]),
                    const SizedBox(height: 8),
                    ClipRRect(borderRadius: BorderRadius.circular(8),
                      child: LinearProgressIndicator(value: earned / maximum, minHeight: 12,
                        color: PQColors.gold, backgroundColor: PQColors.background,
                        semanticsLabel: s.tr('تقدم العالم', 'World progress'))),
                  ])),
                  const SizedBox(width: 12),
                  Image.asset('assets/design/art/rewards/treasure_chest.png', width: 62,
                    height: 58, fit: BoxFit.contain, excludeFromSemantics: true),
                ])),
            ]),
          ),
          const SizedBox(height: 20),
          LayoutBuilder(builder: (context, bounds) {
            const gap = 12.0;
            final columns = ((bounds.maxWidth + gap) / (48 + gap)).floor().clamp(1, 4).toInt();
            final size = (bounds.maxWidth - gap * (columns - 1)) / columns;
            return Wrap(textDirection: TextDirection.ltr, spacing: gap, runSpacing: gap, children: [
              for (final (index, level) in levels.skip(page * perPage).take(perPage).indexed)
                SizedBox(width: size, height: math.min(size, 104.0),
                  child: _levelGridTile(level, page * perPage + index + 1, ratings[level.id] ?? 0)),
            ]);
          }),
          if (pages > 1) Padding(padding: const EdgeInsets.only(top: 20), child: Wrap(
            alignment: WrapAlignment.center, children: [
              for (var index = 0; index < pages; index++)
                IconButton(tooltip: s.tr('صفحة ${index + 1}', 'Page ${index + 1}'),
                  onPressed: () => setState(() => _levelPage = index),
                  icon: Icon(Icons.circle, size: 12, color: page == index ? PQColors.white : PQColors.purple)),
            ],
          )),
        ]));
      },
    );
  }

  Widget _levelGridIcon(String name, double size) => Image.asset(
    'assets/design/ui/icons/$name.png', width: size, height: size, excludeFromSemantics: true);

  Widget _levelRatingStar(double size, {required bool earned}) => ShaderMask(
    shaderCallback: (bounds) => const LinearGradient(
      begin: Alignment.topCenter,
      end: Alignment.bottomCenter,
      colors: [Color(0xFFFFF1A2), Color(0xFFFFBC20), Color(0xFFF2910A)],
    ).createShader(bounds),
    child: Icon(earned ? Icons.star_rounded : Icons.star_border_rounded,
      size: size, color: earned ? Colors.white : Colors.white38),
  );

  Widget _levelGridTile(LevelSpec level,int position,int stars){
    final playable=level.unlocked || stars>0;
    final completed=stars>0;
    final lighting=PQLevelTileLighting.forState(
      playable:playable,completed:completed);
    final imageId=_publishedLevelImage(level.id);
    final master=VerifiedLevelImage(level:level,fit:BoxFit.cover);
    return Semantics(
      label:s.tr(
        'المرحلة ${level.code}، ${completed ? 'مكتملة' : playable ? 'متاحة للعب' : 'مقفولة'}',
        'Level ${level.code}, ${completed ? 'completed' : playable ? 'ready to play' : 'locked'}'),
      enabled:playable,button:playable,
      child:Container(
        decoration:lighting.outer,
        child:Material(color:Colors.transparent,
          borderRadius:PQLevelTileLighting.radius,
          clipBehavior:Clip.antiAlias,
          child:Ink(
            decoration:lighting.face,
            child:InkWell(onTap:playable?()=>_navigate(5,{'level':level.id}):null,
              child:Stack(fit:StackFit.expand,children:[
                // Published stage image fills the WHOLE tile. If no stage
                // artwork is assigned, the SHA-pinned puzzle master is shown.
                _verifiedStudioArtwork(imageId,fallback:master,fit:BoxFit.cover),
                ColoredBox(color:Colors.black.withValues(
                  alpha:completed ? 0 : playable ? 0.25 : 0.64)),
                DecoratedBox(decoration:BoxDecoration(gradient:LinearGradient(
                  begin:Alignment.topCenter,end:Alignment.bottomCenter,
                  colors:[Colors.transparent,
                    Colors.black.withValues(alpha:completed ? .08 : .78)]))),
                Positioned(top:4,left:6,child:Text('$position',
                  style:TextStyle(color:Colors.white,fontSize:19,
                    fontWeight:FontWeight.w800,
                    shadows:lighting.textShadows))),
                if(completed)Positioned(left:0,right:0,bottom:4,
                  child:Row(mainAxisAlignment:MainAxisAlignment.center,
                    textDirection:TextDirection.ltr,children:[
                    for(var i=0;i<3;i++)
                      _levelRatingStar(16,earned:i<stars),
                  ]))
                else Positioned(bottom:3,right:4,
                  child:playable
                    ?Icon(Icons.play_circle_fill_rounded,
                        color:lighting.iconColor,size:23)
                    :_levelGridIcon('lock',20)),
              ]),
            ),
          ),
        ),
      ),
    );
  }
  LevelSpec? get _currentLevel=>widget.extra['challenge']!=null?s.level('${widget.extra['level']??''}'):s.practiceMode
      ? (s.level('${widget.extra['level']??''}') ?? s.localLevel('${widget.extra['level']??''}'))
      : s.level('${widget.extra['level']??''}');
  Widget _levelPreview() {
    final level = _currentLevel;
    if (level == null) return PQEmpty(text: s.tr('المرحلة غير متاحة', 'Level unavailable'));
    final minutes = (level.limit ~/ 60).toString().padLeft(2, '0');
    final seconds = (level.limit % 60).toString().padLeft(2, '0');
    final heading = Theme.of(context).textTheme.titleLarge?.copyWith(
      fontWeight: FontWeight.bold);
    return LayoutBuilder(builder: (context, bounds) {
      final density = (bounds.maxHeight / 720).clamp(.65, 1.0).toDouble();
      final gap = 12 * density;
      return Center(child: ConstrainedBox(
      constraints: const BoxConstraints(maxWidth: 390),
      child: Column(children: [
        Expanded(child: SingleChildScrollView(
          padding: EdgeInsets.fromLTRB(14 * density, 8 * density,
            14 * density, 10 * density),
          child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            Center(child: ConstrainedBox(constraints: const BoxConstraints(maxWidth: 330),
              child: Container(
                width: double.infinity, height: 196 * density,
                foregroundDecoration: BoxDecoration(
                  border: Border.all(color: PQColors.white, width: 2.5),
                  borderRadius: BorderRadius.circular(20)),
                decoration: BoxDecoration(color: PQColors.surface, borderRadius: BorderRadius.circular(20)),
                clipBehavior: Clip.antiAlias,
                child: VerifiedLevelImage(level: level, fit: BoxFit.cover),
              ),
            )),
            SizedBox(height: gap),
            Row(children: [
              Expanded(child: _previewMetric(_previewArt('puzzle_piece', 32 * density),
                s.tr('${level.pieceCount} قطعة', '${level.pieceCount} pieces'))),
              SizedBox(width: 12 * density),
              Expanded(child: _previewMetric(const Icon(Icons.timer_outlined, size: 30),
                s.tr('الحد $minutes:$seconds', 'Limit $minutes:$seconds'))),
            ]),
            SizedBox(height: gap),
            _previewPanel(minHeight: 142 * density, child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                Text(s.tr('الهدف', 'Goal'),style:heading,
                  textAlign:TextAlign.center),
                SizedBox(height: 8 * density),
                Row(children: [
                  _levelGridIcon('missions_gold', 34 * density),
                  SizedBox(width: 10 * density),
                  Expanded(child:Text(s.tr(
                    'ركّب كل القطع لإكمال الصورة قبل انتهاء الوقت.',
                    'Fit all the pieces to complete the picture before time runs out.'),
                    textAlign:TextAlign.center,
                    style:TextStyle(fontSize:math.max(12,14*density)))),
                ]),
              ],
            )),
            SizedBox(height: gap),
            _previewPanel(minHeight: 142 * density, child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.stretch,children: [
                Text(s.tr('المكافآت', 'Rewards'),style:heading,
                  textAlign:TextAlign.center),
                SizedBox(height: 8 * density),
                Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  _previewReward(_previewArt('coins_stack', 31 * density), s.tr('٥٠٠ لأول إكمال', '500 on first clear')),
                  _previewReward(_levelRatingStar(31 * density, earned: true), s.tr('حتى ٣ نجوم', 'Up to 3 stars')),
                  _previewReward(_previewArt('puzzle_piece', 31 * density), s.tr('صورة للمجموعة', 'Collection picture')),
                ]),
              ],
            )),
          ]),
        )),
        Padding(padding: const EdgeInsets.fromLTRB(32, 8, 32, 12),
          child: Row(children: [
            Expanded(child: PQAction(label: s.tr('ابدأ المرحلة', 'Start Level'), icon: Icons.play_arrow,
              onPressed: level.unlocked ? () => _navigate(6, {'level': level.id}) : null)),
            const SizedBox(width:8),
            PopupMenuButton<String>(
              tooltip: s.tr('خيارات المرحلة', 'Level options'),
              onSelected: (action) {
                if (action == 'offline') {
                  _navigate(6, {'level': level.id, 'offline': true});
                } else {
                  _navigate(31);
                }
              },
              itemBuilder: (_) => [
                PopupMenuItem(value: 'offline', enabled: level.unlocked,
                  child: Text(s.tr('اللعب دون اتصال (تذكرة خادم)', 'Play Offline (server ticket)'))),
                PopupMenuItem(value: 'help', child: Text(s.tr('طريقة اللعب', 'How to Play'))),
              ],
            ),
          ]),
        ),
      ]),
      ));
    });
  }

  Widget _previewArt(String name, double size) => Image.asset(
    'assets/design/art/rewards/$name.png', width: size, height: size,
    fit: BoxFit.contain, excludeFromSemantics: true);

  Widget _previewPanel({required double minHeight, required Widget child}) => Container(
    constraints: BoxConstraints(minHeight: minHeight),
    alignment: Alignment.center,
    padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
    decoration: BoxDecoration(
      gradient: const LinearGradient(colors: [Color(0xFF382764), Color(0xFF211D47)]),
      borderRadius: BorderRadius.circular(16),
      border: Border.all(color: const Color(0xFF655A8A)),
      boxShadow: const [BoxShadow(color: Colors.black38, blurRadius: 5, offset: Offset(0, 3))],
    ),
    child: child,
  );

  Widget _previewMetric(Widget icon, String label) => ConstrainedBox(
    constraints: const BoxConstraints(minHeight: 48),
    child: Row(mainAxisAlignment: MainAxisAlignment.center, children: [
      icon,
      const SizedBox(width: 6),
      Flexible(child: Text(label, style: const TextStyle(fontWeight: FontWeight.bold))),
    ]),
  );

  Widget _previewReward(Widget icon, String label) => Expanded(child: Column(
    mainAxisSize:MainAxisSize.min,children: [icon, const SizedBox(height: 4),
      Text(label,maxLines:2,overflow:TextOverflow.ellipsis,
        textAlign:TextAlign.center,style:const TextStyle(fontSize:12))],
  ));

  Widget _play(){
    // Never swap an in-flight server attempt onto a bundled/offline revision.
    final level=_pinnedGameplayLevel??=_currentLevel;
    final practice=_pinnedPracticeMode??=s.practiceMode;
    if(level==null)return PQEmpty(text:s.tr('المرحلة غير متاحة','Level unavailable'));
    final challengeId=widget.extra['challenge']?.toString();
    final gameplay = PuzzleGameplay(key:_gameplayKey,level:level,session:s,
      challengeId:challengeId,challengeMode:widget.extra['challenge_mode']?.toString(),
      setupRemainingMs:widget.extra['setup_remaining_ms'] is int?widget.extra['setup_remaining_ms'] as int:null,
      practice:challengeId==null&&practice,offlineTicket:widget.extra['offline']==true&&!practice,
      onExit:()=>Navigator.pop(context),
      onLocalCompleted: () {
        if (mounted) setState(() => _completionPending = true);
      },
      onCompleted: (response) {
        if (!mounted) return;
        unawaited(s.refreshPlayer().catchError((Object _) {}));
        if(challengeId==null&&!practice && response['state']=='completed'){
          unawaited(MetaAppEvents.levelCompleted(
            worldId:level.worldId,levelCode:level.code,
            stars:number(response['rating'])));
        }
        Navigator.of(context).pushReplacement(MaterialPageRoute(builder: (_) =>
          ScreenPage(session: s, id: challengeId==null?7:42,
            extra:challengeId==null?{'level':level.id,'result':response}:
              {'challenge':challengeId})));
      },
    );
    return Stack(fit: StackFit.expand, children: [
      Offstage(offstage: _completionPending, child: gameplay),
      if (_completionPending) _completionView(level, const {}, pending: true, practice:practice),
    ]);
  }

  /// Completion header and result CTA share the same forward navigation.
  /// Only published, server-unlocked levels may be entered.
  Future<void> _openNextStage() async {
    final level=_currentLevel;
    if(level==null)return;
    final result=obj(widget.extra['result']);
    final attemptId='${result['id']??''}';
    if(attemptId.isNotEmpty&&!s.practiceMode){
      await RewardedAdsService.showBetweenLevels(s,attemptId);
    }
    if(s.authenticated&&!s.offline){
      try{await s.refreshCatalog().timeout(const Duration(seconds:18));}
      catch(_){/* Reuse last authorized catalog when temporarily offline. */}
    }
    if(!mounted)return;
    final next=nextPlayableStageInWorld(s.levels,level);
    if(next!=null){
      Navigator.of(context).pushReplacement(MaterialPageRoute(builder:(_)=>
        ScreenPage(session:s,id:6,extra:{'level':next.id})));
      return;
    }
    // World finished or next stage locked: show the same world's levels.
    await s.chooseWorld(level.worldId);
    if(!mounted)return;
    Navigator.of(context).pushReplacement(MaterialPageRoute(builder:(_)=>
      ScreenPage(session:s,id:4,extra:{'world':level.worldId})));
  }

  Widget _complete() => _completionView(_currentLevel, obj(widget.extra['result']));

  Widget _completionView(LevelSpec? level, Map<String, dynamic> result, {bool pending = false, bool practice=false}) {
    final rating = number(result['rating']).clamp(0, 3);
    return Stack(fit: StackFit.expand, children: [
      Image.asset('assets/images/celebrate.png', fit: BoxFit.cover, excludeFromSemantics: true),
      Column(children: [
        // Scale the entire result card to the available viewport. No vertical
        // scrolling or clipped controls on compact Android phones.
        Expanded(child: FittedBox(fit:BoxFit.scaleDown,
        child: Padding(padding: const EdgeInsets.fromLTRB(16, 8, 16, 6),
        child: Center(child: ConstrainedBox(constraints: const BoxConstraints(maxWidth: 358),
          child: Column(children: [
            if (rating == 3)
              Image.asset('assets/design/art/rewards/stars_three.png',
                width: 210, height: 82, fit: BoxFit.contain)
            else
              Row(mainAxisAlignment: MainAxisAlignment.center, children: [
                for (var i = 0; i < 3; i++)
                  SizedBox(width: i == 1 ? 68 : 55, height: 82,
                    child: ShaderMask(
                      shaderCallback: (bounds) => const LinearGradient(
                        begin: Alignment.topCenter, end: Alignment.bottomCenter,
                        colors: [Color(0xFFFFF1A2), Color(0xFFFFBC20), Color(0xFFF2910A)],
                      ).createShader(bounds),
                      child: Icon(i < rating ? Icons.star_rounded : Icons.star_border_rounded,
                        size: i == 1 ? 68 : 55, color: i < rating ? Colors.white : Colors.white38),
                    )),
              ]),
            Container(
              width: double.infinity,
              padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 10),
              decoration: BoxDecoration(
                gradient: const LinearGradient(colors: [Color(0xFFFF587C), Color(0xFFD4165C)]),
                borderRadius: BorderRadius.circular(18),
                border: Border.all(color: const Color(0xFFFFACC5), width: 2),
                boxShadow: const [BoxShadow(color: Colors.black54, blurRadius: 8, offset: Offset(0, 4))],
              ),
              child: Text(s.tr('اكتملت المرحلة!', 'Level Complete!'), textAlign: TextAlign.center,
                style: const TextStyle(fontSize: 27, fontWeight: FontWeight.w700)),
            ),
            const SizedBox(height: 12),
            if (level != null) Container(
              width: 262, height: 262, clipBehavior: Clip.antiAlias,
              decoration: BoxDecoration(borderRadius: BorderRadius.circular(18),
                border: Border.all(color: PQColors.white, width: 3), boxShadow: const [
                  BoxShadow(color: Color(0xFFFF759A), blurRadius: 14),
                ]),
              child: VerifiedLevelImage(level: level, width: 262, height: 262),
            ),
            const SizedBox(height: 18),
            if (pending) ...[
              Text(practice
                ? s.tr('اكتملت المرحلة تدريبياً. لا مكافآت أو نجوم معتمدة دون اتصال.',
                    'Practice complete. No verified coins or stars were awarded.')
                : s.tr('اكتملت الصورة — المكافأة قيد المزامنة', 'Puzzle complete — reward awaiting sync'),
                textAlign: TextAlign.center),
              const SizedBox(height: 12),
              if(practice) ...[
                PQAction(label:s.tr('إعادة المحاولة','Replay practice'),onPressed:()async{
                  setState(()=>_completionPending=false);
                  await _gameplayKey.currentState?.restartPractice();
                }),
                const SizedBox(height:8),
                PQAction(label:s.tr('العودة إلى العوالم','Back to worlds'),outlined:true,onPressed:_home),
              ]
              else PQAction(label: s.tr('إعادة المزامنة', 'Retry sync'),
                onPressed: () async => _gameplayKey.currentState?.retryCompletion()),
            ] else ...[
              Row(mainAxisAlignment: MainAxisAlignment.spaceEvenly, children: [
                _resultStat('coins_stack', result['coins_awarded']?.toString() ?? '—',
                  s.tr('عملات مكتسبة', 'Coins earned')),
                _resultStat('stars_three', '$rating / 3', s.tr('التقييم', 'Rating')),
                _resultStat('puzzle_piece', s.tr('الصورة', 'Picture'), s.tr('المجموعة', 'Collection')),
              ]),
              if(shouldOfferStageBonus(result,
                  alreadyClaimed:_bonusCoinsClaimed,
                  authenticated:s.authenticated,offline:s.offline))
                Padding(padding:const EdgeInsets.only(top:14),
                  child:PQAction(
                    label:_pendingBonusAttemptId=='${result['id']??''}' &&
                          _pendingBonusRewardId!=null
                      ? s.tr('جارٍ التحقق تلقائيًا من المكافأة', 'Reward confirmation running automatically')
                      : (PuzzleAdPolicy.instance.rewardedEnabled &&
                          PuzzleAdPolicy.instance.unit('rewarded')!=null
                          ? s.tr('ضاعف عملات المرحلة بإعلان اختياري (+500)',
                              'Double stage coins with an optional ad (+500)')
                          : s.tr('مضاعفة العملات: تحقق من توفر الإعلان',
                              'Double coins: check ad availability')),
                    onPressed:()=>_perform(()async{
                      final attempt='${result['id']??''}';
                      if(attempt.isEmpty)return;
                      // A player who already watched the ad can check the
                      // signed server result without paying another impression.
                      if(_pendingBonusAttemptId==attempt &&
                         _pendingBonusRewardId!=null){
                        _trackBonusVerification(attempt,_pendingBonusRewardId!);
                        return; // Automatic SSV checks, no extra advertisement.
                      }
                      final watched=await RewardedAdsService(s).showRewarded(
                        attemptId:attempt,kind:'bonus_coins');
                      if(watched['ad_not_completed']==true){
                        _notice(s.tr('لم يصل إشعار إكمال الإعلان من Google. حاول عرض الإعلان مرة أخرى.',
                                     'No ad-completion signal was received. You may try again.'));
                        return;
                      }
                      if(watched['verification_pending']==true){
                        _trackBonusVerification(
                          attempt,'${watched['reward_request_id']}');
                        return; // Grant will update the result UI automatically.
                      }
                      if(watched['test_ad']==true){
                        _notice(s.tr('إعلان تجريبي: لن تضاف عملات فعلية.',
                                     'Test ad: no real coins were awarded.'));
                        return;
                      }
                      if(watched['confirmed']!=true && watched['already_granted']!=true){
                        _notice(s.tr('تعذر التحقق من المكافأة حتى الآن. تحقق مجددًا لاحقًا.',
                          'Reward not verified yet. Check again later.'));
                        return;
                      }
                      if(mounted)setState((){
                        _bonusCoinsClaimed=true;
                        _pendingBonusRewardId=null;
                        _pendingBonusAttemptId=null;
                      });
                      _successNotice(s.tr('تم اعتماد المكافأة بعد تحقق Google.',
                                   'Bonus confirmed by Google SSV.'));
                    }),
                  )),
            ],
          ]),
        )),
        ))),
        if (!pending) Center(child: ConstrainedBox(
          constraints: const BoxConstraints(maxWidth: 390),
          child: Padding(padding: const EdgeInsets.fromLTRB(32, 8, 32, 12), child: Column(
                mainAxisSize: MainAxisSize.min, children: [
                PQAction(label: s.tr('المرحلة التالية', 'Next Level'), icon: Icons.play_arrow,
                  onPressed: () => _perform(_openNextStage)),
                const SizedBox(height: 10),
                PQCTA(label: s.tr('إعادة اللعب', 'Replay'), icon: Icons.replay,
                  onPressed: level == null ? null : () async {
                    final confirmed = await showDialog<bool>(context: context, builder: (dialog) =>
                      PuzzleDialog(title: Text(s.tr('إعادة المرحلة؟', 'Replay this level?')), actions: [
                        TextButton(onPressed: () => Navigator.pop(dialog),
                          child: Text(s.tr('إلغاء', 'Cancel'))),
                        FilledButton(onPressed: () => Navigator.pop(dialog, true),
                          child: Text(s.tr('إعادة اللعب', 'Replay'))),
                      ]));
                    if (confirmed != true || !mounted) return;
                    Navigator.of(context).pushReplacement(MaterialPageRoute(builder: (_) =>
                      ScreenPage(session: s, id: 6, extra: {'level': level.id})));
                  }),
              ])),
        )),
      ]),
    ]);
  }

  Widget _resultStat(String art, String value, String label) => Flexible(child: Semantics(
    label: '$label: $value',
    child: Row(mainAxisSize: MainAxisSize.min, children: [
      Image.asset('assets/design/art/rewards/$art.png', width: 30, height: 30,
        fit: BoxFit.contain, excludeFromSemantics: true),
      const SizedBox(width: 4),
      Flexible(child: Text(value, style: const TextStyle(fontWeight: FontWeight.w700))),
    ]),
  ));

  final Map<String,Future<Map<String,dynamic>>> _queries={};
  // Never present missing server-owned reward data as an empty success.
  Widget _unavailableRewardData(String path,{bool needsAccount=false}) =>
    Center(child:Padding(padding:const EdgeInsets.all(24),child:Column(
      mainAxisSize:MainAxisSize.min,children:[
      Icon(needsAccount?Icons.account_circle_outlined:Icons.wifi_off_rounded,
        color:PQColors.gold,size:48),
      const SizedBox(height:14),
      Text(needsAccount
        ? s.tr('المهام والمكافآت الرسمية تحتاج حساب ضيف متصل أو حسابًا مسجلًا.',
          'Official missions and rewards need an online guest or registered account.')
        : s.tr('تعذر تحميل بيانات المهام والمكافآت. يمكنك مواصلة لعب البازل دون اتصال.',
          'Missions and rewards are unavailable. You can still play puzzles offline.'),
        textAlign:TextAlign.center),
      const SizedBox(height:16),
      PQAction(label:needsAccount
          ? s.tr('تسجيل الدخول أو اللعب كضيف','Sign in or continue as guest')
          : s.tr('إعادة تحميل البيانات','Retry loading'),
        onPressed:needsAccount?()=>_navigate(18):()=>_reload(path)),
    ])));

  Widget _cachedRewardView(String path,Widget content)=>Column(children:[
    Padding(padding:const EdgeInsets.fromLTRB(16,8,16,4),
      child:Row(children:[
        const Icon(Icons.cloud_off_rounded,color:PQColors.gold,size:19),
        const SizedBox(width:8),
        Expanded(child:Text(
          s.tr('آخر بيانات محفوظة. تحصيل المكافآت يتطلب اتصالًا بالخادم.',
            'Showing saved data. Claims require a server connection.'),
          style:const TextStyle(fontSize:12,color:PQColors.muted))),
        TextButton(onPressed:()=>_reload(path),
          child:Text(s.tr('تحديث','Refresh'))),
      ])),
    Expanded(child:content),
  ]);

  Widget _data(String path,Widget Function(Map<String,dynamic>) builder){
    const safeOffline={'missions','collections','village','shop','rewards/daily','leaderboard/weekly'};
    if(!s.authenticated||s.reauthenticationRequired){
      if(s.offlineGuest && safeOffline.contains(path)){
        return _unavailableRewardData(path,needsAccount:true);
      }
      return PQEmpty(text:s.tr('سجّل الدخول أو تابع كضيف لعرض بياناتك',
        'Sign in or play as guest to view your data'));
    }
    return FutureBuilder<Map<String,dynamic>>(
      key:ValueKey('$_screenIdentityEpoch:$path'),
      future:_queries.putIfAbsent(path,()=>s.fetch(path,path)),
      builder:(ctx,snapshot){
        final stored=s.cached(path);
        final hasStored=stored.isNotEmpty;
        if(snapshot.connectionState!=ConnectionState.done){
          if(snapshot.hasData&&!s.isStale(path))return builder(snapshot.data!);
          if(hasStored)return _cachedRewardView(path,builder(stored));
          return Center(child:PQInlineStatus(
            state:PQInlineState.loading,message:s.tr('جاري التحميل','Loading')));
        }
        if(snapshot.hasError){
          if(snapshot.error is ApiException &&
              (snapshot.error as ApiException).status==0){
            return _unavailableRewardData(path);
          }
          return Center(child:PQInlineStatus(
            state:s.offline?PQInlineState.offline:PQInlineState.error,
            message:_errorText(snapshot.error!),onRetry:()=>_reload(path)));
        }
        final data=snapshot.data??{};
        if(s.isStale(path))return _cachedRewardView(path,builder(data));
        return builder(data);
      },
    );
  }
  void _reload(String path) {
    if (!mounted) return;
    setState(() {
      _queries.remove(path);
    });
  }
  Widget _missions()=>_data('missions',(data){
    final missions=arr(data['missions']).map(obj).toList();
    final entries=_showEvents?const <Map<String,dynamic>>[]:missions;
    return Column(crossAxisAlignment:CrossAxisAlignment.stretch,children:[
      Padding(padding:const EdgeInsets.fromLTRB(12,6,12,6),
        child:_designTabs(s.tr('المهام','Missions'),s.tr('الأحداث','Events'),
          _showEvents,(value)=>setState(()=>_showEvents=value))),
      Expanded(child:ListView(
        key:const ValueKey('missions-single-scroll-list'),
        padding:const EdgeInsets.fromLTRB(12,6,12,12),
        children:[
          if(entries.isEmpty)
            Padding(padding:const EdgeInsets.symmetric(vertical:14),
              child:_previewPanel(minHeight:85,child:Text(
                _showEvents?s.tr('لا توجد فعاليات متاحة حاليًا',
                    'No events are available right now.')
                :s.tr('لا توجد مهام منشورة حاليًا.',
                    'No missions are published right now.'),
                textAlign:TextAlign.center))),
          for(final entry in entries)_missionCard(entry),
          const SizedBox(height:5),
          Material(color:Colors.transparent,
            borderRadius:BorderRadius.circular(14),clipBehavior:Clip.antiAlias,
            child:InkWell(onTap:()=>_navigate(33),
              child:_previewPanel(minHeight:68,child:Row(children:[
                _previewArt('treasure_chest',43),
                const SizedBox(width:10),
                Expanded(child:Column(crossAxisAlignment:CrossAxisAlignment.start,
                  mainAxisSize:MainAxisSize.min,children:[
                    Text(s.tr('المكافأة اليومية','Daily Reward'),
                      style:Theme.of(context).textTheme.titleMedium),
                    Text(s.tr('عرض تقويم المكافآت','View reward calendar'),
                      style:const TextStyle(fontSize:11)),
                  ])),
                const Icon(Icons.chevron_left_rounded,color:PQColors.gold),
              ]))),
          ),
        ]),
      ),
    ]);
  });

  Widget _missionCard(Map<String,dynamic> mission){
    final progress=number(mission['progress']);
    final goal=number(mission['target']);
    final title=mission['name'] is Map
      ?localized(mission['name'],s.arabic)
      :'${mission['name']??mission['id']}';
    return Padding(padding:const EdgeInsets.only(bottom:8),
      child:_previewPanel(minHeight:77,child:Row(children:[
        _previewArt('puzzle_piece',40),
        const SizedBox(width:9),
        Expanded(child:Column(crossAxisAlignment:CrossAxisAlignment.start,
          mainAxisSize:MainAxisSize.min,children:[
          Text(title,maxLines:2,overflow:TextOverflow.ellipsis,
            style:const TextStyle(fontWeight:FontWeight.bold,fontSize:13)),
          const SizedBox(height:7),
          _designProgress(progress,goal),
          const SizedBox(height:3),
          Text('$progress / $goal',textDirection:TextDirection.ltr,
            style:const TextStyle(fontSize:11,color:PQColors.muted)),
        ])),
        const SizedBox(width:8),
        Column(mainAxisSize:MainAxisSize.min,children:[
          Row(mainAxisSize:MainAxisSize.min,children:[
            _previewArt('coins_stack',25),
            const SizedBox(width:3),
            Text('+${number(mission['reward_coins'])}',
              textDirection:TextDirection.ltr,
              style:const TextStyle(fontWeight:FontWeight.bold,fontSize:12)),
          ]),
          const SizedBox(height:4),
          PQMissionClaimButton(compact:true,
            eligible:mission['eligible']==true && !s.offline && !s.isStale('missions'),
            claimed:mission['claimed']==true,arabic:s.arabic,
            onClaim:()=>_perform(()async{
              await s.mutate('missions/${mission['id']}/claim');
              if(mounted)_reload('missions');
            })),
        ]),
      ])));
  }

  Widget _designTabs(String first, String second, bool secondSelected, ValueChanged<bool> onSelect) =>
    Container(decoration: BoxDecoration(color: PQColors.surface, borderRadius: BorderRadius.circular(24)),
      child: Row(children: [
        for (var index = 0; index < 2; index++)
          Expanded(child: TextButton(
            style: TextButton.styleFrom(
              minimumSize: const Size(48, 48), foregroundColor: PQColors.white,
              backgroundColor: (index == 1) == secondSelected ? PQColors.purple : Colors.transparent),
            onPressed: () => onSelect(index == 1), child: Text(index == 0 ? first : second))),
      ]),
    );

  Widget _designProgress(int current, int total) => ClipRRect(borderRadius: BorderRadius.circular(8),
    child: LinearProgressIndicator(value: total <= 0 ? 0 : (current / total).clamp(0.0, 1.0),
      color: PQColors.actionGreen, backgroundColor: PQColors.background, minHeight: 10));

  Widget _collections()=>_data('collections',(data){
    final worlds=_homeWorldIds();
    final confirmed=_completedLevelsFor(data);
    return Column(children:[
      Padding(padding:const EdgeInsets.fromLTRB(12,8,12,8),
        child:_designTabs(s.tr('الصور','Pictures'),s.tr('الشارات','Badges'),
          _showBadges,(value)=>setState(()=>_showBadges=value))),
      if(_showBadges)
        Expanded(child:ListView(padding:const EdgeInsets.all(12),children:[
          for(final entry in const [
            ['first_steps','First Steps'],
            ['green_valley_explorer','Green Valley Explorer'],
            ['perfect_solver','Perfect Solver'],
            ['star_collector','Star Collector'],
            ['puzzle_master','Puzzle Master'],
          ])PQCard(child:PQTrophyBadge(title:entry[1],criterion:entry[0],
              earned:arr(data['achievements']).contains(entry[0]))),
        ]))
      else ...[
        Padding(padding:const EdgeInsets.symmetric(horizontal:16,vertical:4),
          child:Text(s.tr('افتح أي صورة مكتسبة واختر تعيين خلفية للشاشة الرئيسية أو شاشة القفل أو كليهما.',
            'Open any collected picture and choose a wallpaper for Home, Lock screen or both.'),
            textAlign:TextAlign.center,style:Theme.of(context).textTheme.bodySmall)),
        Expanded(child:PageView.builder(
          key:const ValueKey('collection-world-carousel'),
          controller:_collectionWorldPages,
          itemCount:worlds.length,
          onPageChanged:(index)=>unawaited(s.chooseWorld(worlds[index])),
          itemBuilder:(context,index){
            final worldId=worlds[index];
            final levels=s.levels.where((l)=>l.worldId==worldId&&l.published).toList();
            final progress=_progressFor(worldId,data);
            final artwork=_publishedWorldArt(worldId);
            final local= switch(worldId){
              'green_valley'=>'green_valley',
              'snow_land'=>'snow_land',
              'desert_ruins'=>'desert_city',
              _=>'floating_island',
            };
            return Padding(padding:const EdgeInsets.symmetric(horizontal:12),
              child:Column(children:[
                SizedBox(height:80,child:_previewPanel(minHeight:72,
                  child:Row(children:[
                    SizedBox(width:60,height:56,child:ClipRRect(
                      borderRadius:BorderRadius.circular(8),
                      child:_verifiedStudioArtwork(
                        (artwork['cover_asset_id']??
                          artwork['background_asset_id']??'').toString(),
                        fallback:Image.asset('assets/design/art/worlds/$local.png',
                          fit:BoxFit.cover),fit:BoxFit.cover))),
                    const SizedBox(width:10),
                    Expanded(child:Text(_homeWorldTitle(worldId),
                      maxLines:1,overflow:TextOverflow.ellipsis,
                      style:Theme.of(context).textTheme.titleMedium)),
                    Text('${progress.percent}%',textDirection:TextDirection.ltr,
                      key:ValueKey('collection-percent-$worldId'),
                      style:const TextStyle(color:PQColors.gold,fontWeight:FontWeight.bold)),
                    const SizedBox(width:8),
                    Text('${index+1}/${worlds.length}',textDirection:TextDirection.ltr),
                  ]))),
                const SizedBox(height:8),
                Expanded(child:levels.isEmpty
                  ?Center(child:PQEmpty(text:s.tr('لا توجد مراحل منشورة في هذا العالم',
                    'No published levels in this world')))
                  :GridView.builder(
                    padding:const EdgeInsets.symmetric(vertical:8),
                    itemCount:levels.length,
                    gridDelegate:const SliverGridDelegateWithFixedCrossAxisCount(
                      crossAxisCount:3,mainAxisSpacing:10,crossAxisSpacing:10),
                    itemBuilder:(context,i)=>_collectionTile(levels[i],
                      confirmed.contains(levels[i].id)))),
                const SizedBox(height:5),
                _previewPanel(minHeight:70,child:Row(children:[
                  Expanded(child:Column(
                    crossAxisAlignment:CrossAxisAlignment.stretch,
                    mainAxisSize:MainAxisSize.min,children:[
                      Text('${progress.completed} / ${progress.total}',
                        textDirection:TextDirection.ltr),
                      _designProgress(progress.completed,progress.total),
                    ])),
                  IconButton(tooltip:s.tr('صندوق المكافأة','Reward Chest'),
                    onPressed:()=>_navigate(16),
                    icon:_previewArt('treasure_chest',40)),
                ])),
                const SizedBox(height:7),
              ]),
            );
          },
        )),
      ],
    ]);
  });

  bool _wallpaperBusy=false;
  Future<void> _setCompletedWallpaper(LevelSpec level,String target) async {
    if(!Platform.isAndroid||_wallpaperBusy||s.reauthenticationRequired)return;
    _wallpaperBusy=true;
    final token=s.api.token;
    try {
      final store=ContentStore();
      late final Uint8List bytes;
      try { bytes=await store.master(level); }
      finally { store.dispose(); }
      if(bytes.length>20*1024*1024)throw const FormatException('Wallpaper is too large');
      if(!mounted||token!=s.api.token||s.reauthenticationRequired)return;
      final applied=await const MethodChannel('puzzlequest/wallpaper').invokeMethod<bool>(
        'setWallpaper',{'png':bytes,'target':target});
      if(applied!=true)throw StateError('Wallpaper not applied');
      if(!mounted)return;
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(
        content:Text(s.tr('تم تعيين الخلفية','Wallpaper updated'))));
    } catch (_) {
      if(!mounted)return;
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(
        content:Text(s.tr('تعذر تعيين الخلفية','Could not set wallpaper'))));
    } finally { _wallpaperBusy=false; }
  }

  Future<void> _shareCompletedWallpaper(LevelSpec level) async {
    if(_wallpaperBusy||s.reauthenticationRequired)return;
    _wallpaperBusy=true;
    final token=s.api.token;
    try {
      final store=ContentStore();
      late final Uint8List bytes;
      try { bytes=await store.master(level); }
      finally { store.dispose(); }
      if(!mounted||token!=s.api.token||s.reauthenticationRequired)return;
      final directory=await getTemporaryDirectory();
      final file=File('${directory.path}/puzzlequest-wallpaper-${level.id}.png');
      await file.writeAsBytes(bytes,flush:true);
      if(!mounted||token!=s.api.token||s.reauthenticationRequired)return;
      await SharePlus.instance.share(ShareParams(
        files:[XFile(file.path,mimeType:'image/png')],
        subject:s.tr('خلفية من PuzzleQuest','PuzzleQuest wallpaper'),
      ));
    } catch(e) {
      if(mounted)ScaffoldMessenger.of(context).showSnackBar(SnackBar(
        content:Text(s.tr('تعذر مشاركة الصورة. حاول مجددًا.','Could not share picture. Please retry.'))));
    } finally { _wallpaperBusy=false; }
  }

  Future<void> _openCompletedPicture(LevelSpec level) async {
    if(_wallpaperBusy||s.reauthenticationRequired)return;
    final token=s.api.token;
    bool current()=>mounted&&token==s.api.token&&!s.reauthenticationRequired;
    await showDialog<void>(context:context,builder:(ctx)=>Dialog(
      backgroundColor:PQColors.surface,
      child:SingleChildScrollView(child:Padding(padding:const EdgeInsets.all(16),child:Column(
        mainAxisSize:MainAxisSize.min,children:[
          Text(s.tr('صورة المرحلة ${level.code}','Level ${level.code} picture'),
            style:Theme.of(ctx).textTheme.titleMedium),
          const SizedBox(height:12),
          AspectRatio(aspectRatio:1,child:ClipRRect(
            borderRadius:BorderRadius.circular(12),
            child:VerifiedLevelImage(level:level,fit:BoxFit.contain))),
          const SizedBox(height:12),
          FilledButton.icon(onPressed:(){
            Navigator.pop(ctx);
            if(current())unawaited(_shareCompletedWallpaper(level));
          },icon:const Icon(Icons.wallpaper),
            label:Text(s.tr('مشاركة أو حفظ الصورة','Share or save picture'))),
          if(Platform.isAndroid) ...[
            const SizedBox(height:8),
            Text(s.tr('تعيين كخلفية للهاتف','Set as phone wallpaper'),
              style:Theme.of(ctx).textTheme.titleSmall),
            Text(s.tr('اختر الشاشة التي تريد تغيير خلفيتها.','Choose which screen to change.'),
              textAlign:TextAlign.center),
            Wrap(spacing:8,runSpacing:8,alignment:WrapAlignment.center,children:[
              for(final target in ['home','lock','both'])
                OutlinedButton(onPressed:(){
                  Navigator.pop(ctx);
                  if(current())unawaited(_setCompletedWallpaper(level,target));
                },child:Text(target=='home'?s.tr('الرئيسية','Home'):
                  target=='lock'?s.tr('شاشة القفل','Lock screen'):s.tr('كلاهما','Both'))),
            ]),
          ],
          TextButton(onPressed:()=>Navigator.pop(ctx),
            child:Text(s.tr('إغلاق','Close'))),
        ]))),
      ));
  }

  Widget _collectionTile(LevelSpec level, bool collected) => Semantics(
    label: s.tr('المرحلة ${level.code}', 'Level ${level.code}'),
    child: InkWell(onTap:collected?()=>_openCompletedPicture(level):null,
      child:Container(
      clipBehavior: Clip.antiAlias,
      decoration: BoxDecoration(color: PQColors.surface, borderRadius: BorderRadius.circular(16),
        border: Border.all(color: collected ? PQColors.gold : PQColors.muted.withValues(alpha: .45), width: 2)),
      child: Stack(fit: StackFit.expand, children: [
        Opacity(opacity: collected ? 1 : .35, child: VerifiedLevelImage(level: level)),
        if (collected)
          const PositionedDirectional(end: 6, bottom: 6,
            child: Icon(Icons.check_circle, color: PQColors.success))
        else Center(child: _levelGridIcon('lock', 25)),
      ]),
    )),
  );

  Widget _leaderboard(){
    final path='leaderboard/coins?scope=$_leaderboardScope';
    final code='${s.player['country_code']??''}';
    return Column(children:[
      Padding(padding:const EdgeInsets.symmetric(horizontal:8,vertical:6),
        child:Wrap(spacing:5,alignment:WrapAlignment.center,children:[
          for(final entry in [
            ('global',s.tr('العالمي','Global')),
            ('friends',s.tr('الأصدقاء','Friends')),
            ('country',s.tr('الدولة','Country')),
          ])ChoiceChip(label:Text(entry.$2),
            selected:_leaderboardScope==entry.$1,
            onSelected:(_)=>setState(()=>_leaderboardScope=entry.$1)),
        ])),
      if(_leaderboardScope=='country')Padding(
        padding:const EdgeInsets.symmetric(horizontal:12),
        child:OutlinedButton.icon(
          onPressed:()=>showCountryPicker(context:context,
            showPhoneCode:false,
            onSelect:(country)async{
              try{
                await s.saveProfile({'country_code':country.countryCode});
                if(mounted)_reload('leaderboard/coins?scope=country');
              }catch(e){
                if(mounted)_notice(s.tr(
                  'تعذر حفظ الدولة، حاول مجددًا.',
                  'Could not save country. Retry.'));
              }
            }),
          icon:const Icon(Icons.public),
          label:Text(code.isEmpty?s.tr('اختر دولتك','Select your country'):
            '${s.tr('الدولة','Country')}: $code'),
        )),
      Expanded(child:_data(path,(data){
        final rows=arr(data['rows']).map(obj).toList();
        final me=obj(data['me']);
        return _scroll(_stack([
          PQSectionTitle(text:s.tr('ترتيب العملات المكتسبة طوال اللعبة',
            'All-time earned coins leaderboard')),
          PQCard(child:Text(
            '${s.tr('ترتيبك','Your rank')}: '
            '${me['rank']??'—'}  ·  🪙 ${number(me['coins'])}',
            textAlign:TextAlign.center,
            style:const TextStyle(color:PQColors.gold,fontWeight:FontWeight.bold))),
          if(_leaderboardScope=='country'&&code.isEmpty)
            PQCard(child:Text(s.tr('اختر دولة لعرض ترتيبها.',
              'Choose your country to see country rankings.'))),
          for(final (index,row) in rows.indexed)
            PQCard(child:ListTile(
              leading:CircleAvatar(backgroundColor:PQColors.gold,
                child:Text('${index+1}',
                  style:const TextStyle(color:PQColors.background))),
              title:Text('${row['name']??''}',
                maxLines:1,overflow:TextOverflow.ellipsis),
              subtitle:Text('${row['country_code']??''}'),
              trailing:Text('🪙 ${number(row['coins'])}',
                textDirection:TextDirection.ltr,
                style:const TextStyle(color:PQColors.gold,fontWeight:FontWeight.bold)),
            )),
          if(rows.isEmpty)PQEmpty(text:s.tr('لا يوجد لاعبون في هذا الترتيب بعد',
            'No players in this ranking yet')),
          PQCard(child:Text(s.tr(
            'الترتيب العام يعرض الحسابات العامة فقط. الدولة يحددها اللاعب، ولا ندّعي التحقق منها من المتجر.',
            'Public rankings respect account visibility. Country is player-selected, not verified from the store.'))),
        ]));
      })),
    ]);
  }
  String _offerTitle(String id) {
    switch(id) {
      case 'hint_pack': return s.tr('حزمة التلميحات','Hint pack');
      case 'shuffle_pack': return s.tr('حزمة خلط القطع','Shuffle pack');
      case 'full_image': return s.tr('عرض الصورة الكاملة','Full image preview');
      case 'starter_pack': return s.tr('حزمة البداية','Starter pack');
      default: return id.replaceAll('_',' ');
    }
  }
  // Dashboard-provided signed shop artwork has priority. Bundled fallbacks
  // are real illustrations and never placeholder Material glyph icons.
  String _offerArt(String id)=>switch(id){
    'hint_pack'=>'assets/design/art/rewards/hint_bulb.png',
    'shuffle_pack'=>'assets/design/art/rewards/puzzle_piece.png',
    'full_image'=>'assets/design/art/worlds/green_valley_puzzle_thumb.png',
    'starter_pack'=>'assets/design/art/rewards/treasure_chest.png',
    _=>'assets/design/art/rewards/coins_stack.png',
  };
  Widget _shopImage(Map<String,dynamic> offer) {
    final fallback=Image.asset(_offerArt('${offer['id']}'),
      width:94,height:94,fit:BoxFit.contain);
    final art=obj(offer['art']);
    final digest='${art['sha256']??''}';
    if(digest.isEmpty)return fallback;
    final future=_shopArtLoads.putIfAbsent(digest,()=>_shopArtStore.fileFor(art));
    return FutureBuilder<File?>(future:future,builder:(context,snapshot) {
      final file=snapshot.data;
      return file==null?fallback:Image.file(file,width:94,height:94,
        fit:BoxFit.contain,errorBuilder:(_,__,___)=>fallback);
    });
  }
  Widget _shop()=>_data('shop',(data){
    final offers=arr(data['offers']).map(obj).toList();
    return _scroll(_stack([
      PQCard(child:Text('${s.tr('رصيدك','Balance')} 🪙 ${s.coins}  •  💡 ${s.hints}')),
      if(offers.isNotEmpty)GridView.builder(
        key:const ValueKey('shop-two-column-grid'),
        shrinkWrap:true,primary:false,
        physics:const NeverScrollableScrollPhysics(),
        itemCount:offers.length,
        gridDelegate:const SliverGridDelegateWithFixedCrossAxisCount(
          crossAxisCount:2,mainAxisSpacing:10,crossAxisSpacing:10,
          childAspectRatio:.60),
        itemBuilder:(context,index){
          final offer=offers[index];
          return PQCard(child:Column(
            mainAxisAlignment:MainAxisAlignment.spaceBetween,
            children:[
              SizedBox(height:76,child:Center(child:_shopImage(offer))),
              Text(_offerTitle('${offer['id']}'),
                textAlign:TextAlign.center,maxLines:2,
                overflow:TextOverflow.ellipsis,
                style:Theme.of(context).textTheme.bodyMedium?.copyWith(
                  fontWeight:FontWeight.bold)),
              Text('${number(offer['price_coins'])} 🪙',
                textDirection:TextDirection.ltr),
              SizedBox(width:double.infinity,child:FilledButton(
                onPressed:()=>_confirmPurchase(offer),
                child:Text(s.tr('شراء','Buy'),maxLines:1))),
            ],
          ));
        }),
      if(offers.isEmpty)PQEmpty(text:s.tr('لا توجد منتجات متاحة','No offers available')),
    ]));
  });
  Future<void> _confirmPurchase(Map<String,dynamic> offer)async{
    final yes=await showDialog<bool>(context:context,builder:(ctx)=>PuzzleDialog(
      title:Text(s.tr('تأكيد الشراء','Confirm purchase')),
      content:Text('${_offerTitle('${offer['id']}')} — ${offer['price_coins']} Coins'),
      actions:[TextButton(onPressed:()=>Navigator.pop(ctx,false),child:Text(s.tr('إلغاء','Cancel'))),
        FilledButton(onPressed:()=>Navigator.pop(ctx,true),child:Text(s.tr('شراء','Buy')))],
    ));
    if(yes==true)await _perform(()async{await s.mutate('shop/purchases',{'offer_id':offer['id']});_reload('shop');});
  }
  Widget _profileSettings()=>_scroll(_stack([
    PQCard(child:ListTile(leading:const Icon(Icons.account_circle,size:44,color:PQColors.gold),
      title:Text(s.displayName),subtitle:Text(s.guest?s.tr('حساب ضيف','Guest account'):'${s.player['email']??''}'),
      onTap:()=>_navigate(26))),
    // Keep the illustrated language control visible before the long settings menu.
    PQCard(child:PQLanguageSwitcher(arabic:s.arabic,onChanged:s.setLanguage)),
    _menuItem(Icons.person,26,s.tr('حسابي','My Account')),
    _menuItem(Icons.emoji_events,34,s.tr('الإنجازات','Achievements')),
    _menuItem(Icons.leaderboard,10,s.tr('الترتيب','Leaderboard')),
    _menuItem(Icons.mail,35,s.tr('الرسائل','Inbox')),
    _menuItem(Icons.security,28,s.tr('الخصوصية','Privacy & Security')),
    _menuItem(Icons.help_center,36,s.tr('مركز المساعدة','Help Center')),
    _menuItem(Icons.settings,40,s.tr('خيارات الموافقات','Consent Options')),
    PQCard(child:SwitchListTile(value:s.reduceMotion,
      title:Text(s.tr('تقليل الحركة','Reduce motion')),
      onChanged:s.setReduceMotion)),
    PQCard(child:SwitchListTile(value:s.soundEnabled,
      title:Text(s.tr('المؤثرات الصوتية','Sound effects')),
      onChanged:s.setSoundEnabled)),
    PQCard(child:SwitchListTile(value:s.hapticsEnabled,
      title:Text(s.tr('الاهتزاز عند التفاعل','Haptic feedback')),
      onChanged:s.setHapticsEnabled)),
    PQAction(label:s.tr('تسجيل الخروج','Log Out'),outlined:true,onPressed:()=>_perform(s.logout,next:18)),
  ]));
  Widget _menuItem(IconData icon,int target,String label)=>PQCard(child:ListTile(
    leading:Icon(icon,color:PQColors.gold),title:Text(label),trailing:const Icon(Icons.chevron_right),onTap:()=>_navigate(target)));
  Widget _gameOverlayInfo(String type)=>_scroll(_stack([
    PQCard(child:Text(s.tr('هذا الإجراء متاح أثناء المحاولة فقط ويُنفّذ من شاشة اللعب الحالية.','This action is available only during an active attempt through the gameplay screen.'))),
    PQAction(label:s.tr('العودة','Back'),onPressed:()=>Navigator.pop(context)),
  ]));
  Widget _chest()=>_scroll(_stack([
    Image.asset('assets/images/chest.png',height:180,errorBuilder:(context,error,stackTrace)=>const Icon(Icons.card_giftcard,size:120)),
    PQSectionTitle(text:s.tr('300 عملة + تلميحان','300 Coins + 2 Hints')),
    PQCard(child:Text(s.tr('يُفتح مرة واحدة بعد إكمال المراحل الخمس وجمع 10 نجوم على الأقل.','Claim once after completing all five stages and earning at least ten stars.'))),
    PQAction(label:s.tr('استلام الصندوق','Claim Chest'),onPressed:()=>_perform(()async{await s.mutate('rewards/chest/claim');})),
  ]));
  Widget _village() => _data('village', (data) {
    final buildings = arr(data['buildings']).map(obj)
        .where((building) => const ['cottage', 'windmill'].contains(building['id'])).toList();
    if (buildings.isEmpty) return PQEmpty(text: s.tr('لا توجد مبانٍ', 'No buildings available'));
    final selected = _selectedBuilding ?? widget.extra['building'];
    final index = math.max(0, buildings.indexWhere((building) => building['id'] == selected));
    final building = buildings[index];
    final id = building['id'];
    final stage = number(building['stage']).clamp(0, 4).toInt();
    final upgrades = arr(building['transitions']).map(obj)
        .where((transition) => number(transition['from_stage']) == stage);
    final next = upgrades.isEmpty ? null : upgrades.first;
    final price = number(next?['price_coins']);
    return _scroll(_stack([
      const SizedBox(height: 22),
      _previewPanel(minHeight: 280, child: Column(children: [
        Text(id == 'cottage' ? s.tr('المنزل', 'Cottage') : s.tr('الطاحونة', 'Windmill'),
          style: Theme.of(context).textTheme.headlineSmall),
        Image.asset('assets/design/art/buildings/stages/${id}_stage_$stage.png',
          height: 230, fit: BoxFit.contain),
        Text(s.tr('الترميم $stage / 4', 'Restoration $stage / 4')),
      ])),
      const SizedBox(height: 16),
      if (next != null) ...[
        Text(s.tr('أكمل المرحلة ${next['requires_level_completed']} · $price عملة',
          'Complete level ${next['requires_level_completed']} · $price coins')),
        const SizedBox(height: 12),
      ],
      PQAction(label: s.tr('رمّم المبنى', 'Restore building'),
        onPressed: next == null || s.coins < price ? null : () => _perform(() async {
          await s.mutate('village/$id/upgrade', {'expected_stage': stage});
          if (mounted) _reload('village');
        })),
      if (buildings.length > 1) ...[
        const SizedBox(height: 12),
        PQAction(label: s.tr('المبنى التالي', 'Next building'), outlined: true,
          onPressed: () => setState(() => _selectedBuilding =
            buildings[(index + 1) % buildings.length]['id'] as String)),
      ],
    ]));
  });

  Widget _daily() => _data('rewards/daily', (data) {
    final calendar = arr(data['calendar']);
    if(calendar.isEmpty)return _unavailableRewardData('rewards/daily');
    final day = number(data['next_day']);
    final claimed = data['claimed_today'] == true;
    final completedCycleDays=number(data['completed_days_in_cycle']);
    final totalClaims=number(data['total_claims']);
    // The calendar GET reports the next day, including after today's claim.
    // Server-approved day survives app restarts and does not move backward.
    final serverClaimedDay=number(data['claimed_day']);
    final claimedDay=claimed && serverClaimedDay>0
      ?serverClaimedDay
      :claimed && day>0 && day<=calendar.length
        ? (day==1?calendar.length:day-1) : null;
    final reward = day > 0 && day <= calendar.length ? obj(calendar[day - 1]) : null;
    final coins = number(reward?['coins']);
    return Stack(fit: StackFit.expand, children: [
      Image.asset('assets/images/celebrate.png', fit: BoxFit.cover, excludeFromSemantics: true),
      Center(child: ConstrainedBox(constraints: const BoxConstraints(maxWidth: 390),
        child: Column(children: [
          Expanded(child: SingleChildScrollView(
            padding: const EdgeInsets.fromLTRB(24, 12, 24, 20),
            child: Column(children: [
              Text(s.tr('تقويم مكافآت ٧ أيام', '7-Day Reward Calendar'),
                textAlign: TextAlign.center, style: const TextStyle(
                  color: Color(0xFFFFDA69), fontWeight: FontWeight.bold, fontSize: 23)),
              if(totalClaims>0)Text(
                s.tr('إجمالي أيام التحصيل: $totalClaims',
                  'Total days claimed: $totalClaims'),
                style:const TextStyle(color:PQColors.white,fontSize:12)),
              const SizedBox(height: 24),
              _previewArt('treasure_chest', 160),
              const SizedBox(height: 24),
              GridView.count(
                crossAxisCount: 4, mainAxisSpacing: 8, crossAxisSpacing: 8,
                shrinkWrap: true, primary: false, physics: const NeverScrollableScrollPhysics(),
                children: [
                  for (final (index, raw) in calendar.indexed)
                    Container(
                      padding: const EdgeInsets.all(4),
                      decoration: BoxDecoration(
                        color: index+1 <= completedCycleDays
                          ?const Color(0xFF245C45):const Color(0xFF3C2C81),
                        borderRadius: BorderRadius.circular(14),
                        border: Border.all(color:index+1 <= completedCycleDays
                            ?PQColors.success:index+1==day && !claimed
                              ?PQColors.gold:const Color(0xFF7770AF)),
                      ),
                      child: Center(child: FittedBox(fit: BoxFit.scaleDown, child: Column(children: [
                        Text(s.tr('يوم ${index + 1}', 'Day ${index + 1}'),
                          style: const TextStyle(fontWeight: FontWeight.bold)),
                        const SizedBox(height: 3),
                        if (index+1 <= completedCycleDays ||
                            index+1==claimedDay && claimed)
                          Icon(Icons.check_circle, size: 22, color: PQColors.success,
                            semanticLabel: s.tr('تم الاستلام', 'Claimed'))
                        else if (index == 6) _levelRatingStar(22, earned: true)
                        else _previewArt('coins_stack', 22),
                        Text('${number(obj(raw)['coins'])}',
                          style: const TextStyle(fontSize: 12, fontWeight: FontWeight.bold)),
                        if (number(obj(raw)['hints']) > 0)
                          Text(s.tr('+${number(obj(raw)['hints'])} تلميح', '+${number(obj(raw)['hints'])} hints'),
                            style: const TextStyle(fontSize: 10)),
                      ]))),
                    ),
                ],
              ),
            ]),
          )),
          Padding(padding: const EdgeInsets.fromLTRB(32, 6, 32, 18),
            child: PQAction(style: PQActionStyle.gold,
              iconAsset:'assets/design/art/rewards/coins_stack.png',
              label: claimed ? s.tr('تم الاستلام اليوم', 'Claimed today')
                : reward == null ? s.tr('استلم مكافأة اليوم', 'Claim today')
                : s.tr('استلم $coins عملة', 'Claim $coins Coins'),
              onPressed: claimed || reward == null || s.offline || s.isStale('rewards/daily')
                ? null : () => _perform(() async {
                await s.mutate('rewards/daily/claim');
                _reload('rewards/daily');
              })),
          ),
        ]),
      )),
    ]);
  });

  Widget _achievements()=>_data('collections',(data)=>_scroll(_stack([
    for(final achievement in const [
      ['first_steps','First Steps'],['green_valley_explorer','Green Valley Explorer'],
      ['perfect_solver','Perfect Solver'],['star_collector','Star Collector'],['puzzle_master','Puzzle Master']])
      PQCard(child:PQTrophyBadge(title:achievement[1],criterion:achievement[0],
        earned:arr(data['achievements']).contains(achievement[0]))),
  ])));
  Widget _inbox()=>_data('inbox',(data)=>_scroll(_stack([
    PQAction(label:s.tr('تحديد الكل كمقروء','Mark all as read'),onPressed:()=>_perform(()async{
      await s.mutate('inbox/read-all',{'snapshot_id':data['read_all_snapshot_id']});_reload('inbox');
    })),
    for(final message in arr(obj(data['messages'])['data']))
      PQCard(child:PQNotificationTile(
        title:'${obj(message)['title']??obj(message)['type']??''}',
        body:'${obj(message)['body']??''}',
        state:obj(message)['expired']==true?PQNotificationState.expired:
          obj(message)['read_at']!=null?PQNotificationState.read:PQNotificationState.unread,
        onOpen:()=>_perform(()async{
          await s.mutate('inbox/read',{'message_id':obj(message)['id']});_reload('inbox');
        }))),
    if(arr(obj(data['messages'])['data']).isEmpty)PQEmpty(text:s.tr('لا توجد إشعارات','No notifications yet')),
  ])));
  final _nameField=TextEditingController();
  final _emailField=TextEditingController();
  final _passwordField=TextEditingController();
  final _confirmPasswordField = TextEditingController();
  final _codeField=TextEditingController();
  final _titleField=TextEditingController();
  final _descriptionField=TextEditingController();
  bool _visiblePassword=false;
  bool _acceptedTerms=false,_confirmedAge=false;
  String _supportCategory="technical_issue";
  picker.XFile? _supportAttachment;
  String? _otpChallengeId;
  DateTime? _resendAvailableAt;
  @override void initState(){
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _registerVisibleTasks();
    if(widget.id==7){
      WidgetsBinding.instance.addPostFrameCallback((_){
        unawaited(_recoverBonusAutomatically());
      });
    }
    if(widget.id==2){
      WidgetsBinding.instance.addPostFrameCallback((_){
        unawaited(_refreshRecentActivity());
        if(mounted)unawaited(_refreshWorldTask(s.selectedWorldId));
      });
    }
    _seenRecoveryEpoch=widget.session.recoveryEpoch;
    _seenCatalogEpoch=widget.session.catalogEpoch;
    _seenBearer=widget.session.api.token;
    widget.session.addListener(_onRecoveredSession);
    final available=_homeWorldIds();
    final initial=math.max(0,available.indexOf(widget.session.selectedWorldId));
    _homeWorldIndex=initial;
    _homeScenePages=PageController(initialPage:initial);
    _homeCollectionPages=PageController(initialPage:initial);
    _collectionWorldPages=PageController(initialPage:initial);
    _showEvents = widget.extra['events'] == true;
    if(widget.id==21){
    _otpChallengeId=obj(widget.extra['challenge'])['challenge_id'] as String?;
    if(_otpChallengeId!=null)_resendAvailableAt=DateTime.now().add(const Duration(seconds:60));
  }}
  void _registerVisibleTasks(){
    bool visible()=>mounted&&s.foreground&&(ModalRoute.of(context)?.isCurrent??true);
    if(!const {1,6,41,42}.contains(widget.id)){
      s.scheduler.register(this,'visible',seconds:()=>s.visibleRefreshSeconds,
        enabled:()=>visible()&&s.authenticated&&!s.offline&&!s.busy&&!s.gameplayMounted,
        run:_refreshVisible);
    }
    if(widget.id==21){
      s.scheduler.register(this,'otp-ui',seconds:()=>1,
        enabled:()=>visible()&&_resendAvailableAt!=null,
        run:()async{if(mounted)setState((){if(_otpWait==0)_resendAvailableAt=null;});});
    }
    if(widget.id==2){
      s.scheduler.register(this,'cosmetic',seconds:()=>6,
        enabled:()=>visible()&&!s.reduceMotion,
        run:()async{if(mounted)setState((){_badgeGlow=!_badgeGlow;_marqueeLeft=!_marqueeLeft;});});
      s.scheduler.register(this,'activity',seconds:()=>s.activityRefreshSeconds,
        enabled:()=>visible()&&!s.offline,run:_refreshRecentActivity);
      s.scheduler.register(this,'world-status',seconds:()=>s.visibleRefreshSeconds,
        enabled:()=>visible()&&s.authenticated&&!s.offline&&
          _offlineTaskBusy.contains(s.selectedWorldId)&&
          !s.worldDownloads.stateFor(s.selectedWorldId).finished,
        run:()=>_refreshWorldTask(s.selectedWorldId,background:true));
    }
  }
  int get _otpWait => _resendAvailableAt==null?0:math.max(0,_resendAvailableAt!.difference(DateTime.now()).inSeconds+1);
  @override void dispose(){
    WidgetsBinding.instance.removeObserver(this);
    widget.session.removeListener(_onRecoveredSession);
    _nameField.dispose();_emailField.dispose();_passwordField.dispose();_confirmPasswordField.dispose();
    s.scheduler.remove(this);
    _codeField.dispose();_titleField.dispose();_descriptionField.dispose();
    _homeScenePages.dispose();
    _homeCollectionPages.dispose();
    _collectionWorldPages.dispose();
    _shopArtStore.dispose();super.dispose();
  }
  Widget _field(String title,TextEditingController controller,{bool secret=false,int lines=1,
    TextInputType? keyboard}) => Padding(padding:const EdgeInsets.symmetric(vertical:7),child:TextField(
      controller:controller,maxLines:lines,obscureText:secret&&!_visiblePassword,
      keyboardType:keyboard,decoration:InputDecoration(labelText:title,
        suffixIcon:secret?IconButton(onPressed:()=>setState(()=>_visiblePassword=!_visiblePassword),
          icon:Icon(_visiblePassword?Icons.visibility_off:Icons.visibility)):null),
    ));
  Widget _signIn()=>_authLayout([
    const SizedBox(height:16),
    Center(child: Image.asset('assets/design/art/characters/hero_avatar.png', height:96)),
    const SizedBox(height:24),
    _field(s.tr('البريد الإلكتروني','Email'),_emailField,keyboard:TextInputType.emailAddress),
    _field(s.tr('كلمة المرور','Password'),_passwordField,secret:true),
    TextButton(onPressed:()=>_navigate(22),child:Text(s.tr('نسيت كلمة المرور؟','Forgot Password?'))),
    PQAction(label:s.tr('تسجيل الدخول','Sign In'),onPressed:()=>_perform(()async{
      final result=await s.login(_emailField.text.trim(),_passwordField.text);
      if(result['state']=='mandatory_email_otp'){
        _navigate(21,{'challenge':obj(result['challenge']),
          'email':_emailField.text.trim(),'purpose':'mandatory_login'});
      }else{if(s.previousGuestToken!=null)await _navigate(29);_home();}
    })),
    const SizedBox(height:10),PQAction(label:s.tr('المتابعة باستخدام Google (قيد التهيئة)','Google Login (setup pending)'),
      outlined:true,onPressed:()=>_notice(s.tr('يتطلب إعداد OAuth Client وتوافق رمز nonce على Android وiOS.','Native OAuth clients and nonce-compatible sign-in must be configured before Google login.'))),
    TextButton(onPressed:()=>_navigate(20),child:Text(s.tr('إنشاء حساب','Create Account'))),
  ]);
  Widget _register()=>_authLayout([
    const SizedBox(height:32),
    _field(s.tr('الاسم من 2 إلى 40 حرفًا','Name (2–40 characters)'),_nameField),
    _field(s.tr('البريد الإلكتروني','Email'),_emailField,keyboard:TextInputType.emailAddress),
    _field(s.tr('كلمة المرور (6–64 حرفًا)','Password (6–64 characters)'),_passwordField,secret:true),
    _field(s.tr('تأكيد كلمة المرور','Confirm password'), _confirmPasswordField, secret:true),
    PQCard(child:CheckboxListTile(value:_acceptedTerms,
      title:Text(s.tr('أوافق على شروط الاستخدام وسياسة الخصوصية','I agree to the Terms and Privacy Policy')),
      subtitle:Text(s.tr('هذه الموافقة لا تشمل إعلانات مخصصة أو تسويقًا','Does not grant personalized advertising or marketing consent')),
      onChanged:(v)=>setState(()=>_acceptedTerms=v??false))),
    PQCard(child:CheckboxListTile(value:_confirmedAge,
      title:Text(s.tr('أؤكد أن عمري 13 عامًا أو أكثر','I confirm I am 13 years of age or older')),
      onChanged:(v)=>setState(()=>_confirmedAge=v??false))),
    PQAction(label:s.tr('إنشاء حساب','Create Account'),onPressed:(!_acceptedTerms||!_confirmedAge)?null:()=>_perform(()async{
      if(_nameField.text.trim().length<2 || _nameField.text.trim().length>40){
        _notice(s.tr('الاسم يجب أن يكون من 2 إلى 40 حرفًا','Name must be 2–40 characters'));
        return;
      }
      if(!_emailField.text.contains('@') || !_emailField.text.contains('.')){
        _notice(s.tr('أدخل بريدًا إلكترونيًا صحيحًا','Enter a valid email address'));
        return;
      }
      if(_passwordField.text.length<6 || _passwordField.text.length>64){
        _notice(s.tr('كلمة المرور من 6 إلى 64 حرفًا','Password must be 6–64 characters'));
        return;
      }
      if (_passwordField.text != _confirmPasswordField.text) {
        _notice(s.tr('كلمتا المرور غير متطابقتين', 'Passwords do not match'));
        return;
      }
      final result=await s.register(_nameField.text.trim(),_emailField.text.trim(),_passwordField.text,
        termsVersion:'v1',ageConfirmed:_confirmedAge,termsAccepted:_acceptedTerms);
      await _navigate(21,{'challenge':obj(result['verification']),
        'email':_emailField.text.trim(),'purpose':'email_verification'});
    })),
    TextButton(onPressed:()=>_navigate(19),child:Text(s.tr('لديك حساب؟','Already registered?'))),
  ]);
  Widget _otp(){final purpose='${widget.extra['purpose']??'email_verification'}';
    return _authLayout([
      _authArt('mail'),
      const SizedBox(height:16),
      Text(_otpChallengeId==null
        ? s.tr('لم يتأكد إرسال الرمز. اضغط إعادة الإرسال عند توفر الخدمة.',
            'Verification delivery is pending. Request a new code when available.')
        : '${s.tr('رمز من 6 أرقام أُرسل إلى','6-digit code sent to')} ${widget.extra['email']??''}'),
      TextField(controller:_codeField,keyboardType:TextInputType.number,
        maxLength:6,autofillHints:const [AutofillHints.oneTimeCode],
        onChanged:(_)=>setState((){}),
        inputFormatters:[FilteringTextInputFormatter.digitsOnly],
        decoration:InputDecoration(labelText:s.tr('رمز التحقق','Verification Code'))),
      PQAction(label:s.tr('تأكيد','Verify'),onPressed:(_codeField.text.length!=6||_otpChallengeId==null)?null:()=>_perform(()async{
        await s.verifyOtp(_otpChallengeId??'',_codeField.text.trim(),purpose);_home();
      })),
      const SizedBox(height:8),
      PQAction(label:_otpWait>0?'${s.tr('إعادة الإرسال بعد','Resend in')} $_otpWait ${s.tr('ث','s')}':s.tr('إعادة إرسال الرمز','Resend code'),outlined:true,
        onPressed:_otpWait>0?null:()=>_perform(()async{
          final result=await s.requestOtp('${widget.extra['email']}',purpose);
          _otpChallengeId='${obj(result['challenge']).isNotEmpty?obj(result['challenge'])['challenge_id']:result['challenge_id']}';
          _resendAvailableAt=DateTime.now().add(const Duration(seconds:60));
          _codeField.clear();
        })) ,
      Text(s.tr('الرمز صالح 10 دقائق، وخمس محاولات كحد أقصى.','Code valid for 10 minutes, maximum five attempts.')),
    ]);
  }
  Widget _forgot()=>_authLayout([
    _authArt('mail'),
    const SizedBox(height:24),
    _field(s.tr('بريد الحساب','Account email'),_emailField,keyboard:TextInputType.emailAddress),
    PQAction(label:s.tr('إرسال رمز الاستعادة','Send Recovery Code'),onPressed:()=>_perform(()async{
      final challenge=await s.requestOtp(_emailField.text.trim(),'password_recovery');
      await _navigate(23,{'challenge':challenge,'email':_emailField.text.trim()});
    })),
  ]);
  Widget _reset()=>_authLayout([
    _field(s.tr('رمز البريد','Email Code'),_codeField,keyboard:TextInputType.number),
    _field(s.tr('كلمة المرور الجديدة','New Password'),_passwordField,secret:true),
    _field(s.tr('تأكيد كلمة المرور','Confirm password'), _confirmPasswordField, secret:true),
    PQAction(label:s.tr('تغيير كلمة المرور','Reset Password'),onPressed:()=>_perform(()async{
      if (_passwordField.text != _confirmPasswordField.text) {
        _notice(s.tr('كلمتا المرور غير متطابقتين', 'Passwords do not match'));
        return;
      }
      await s.resetPassword('${obj(widget.extra['challenge'])['challenge_id']}',_codeField.text.trim(),_passwordField.text);
    },next:19)),
  ]);
  Widget _guest()=>_authLayout([
    Center(child: _previewArt('puzzle_piece', 130)),
    PQCard(child:Text(s.tr('يمكنك اللعب بدون حساب. لا تُكرر مكافأة البداية عند التسجيل.','Play without an account. Initial bonuses cannot be duplicated when registering.'))),
    PQCard(child:CheckboxListTile(value:_confirmedAge,
      title:Text(s.tr('أؤكد أن عمري 13 عامًا أو أكثر','I confirm I am 13 or older')),
      onChanged:(v)=>setState(()=>_confirmedAge=v??false))),
    PQAction(label:s.tr('ابدأ كضيف','Start as Guest'),onPressed:!_confirmedAge?null:()=>_perform(
      ()=>s.startGuest(ageConfirmed:_confirmedAge),next:2)),
    const SizedBox(height:8),
    PQAction(label:s.tr('العب دون اتصال (تدريب)','Play offline (practice)'),outlined:true,
      onPressed:!_confirmedAge?null:()=>_perform(s.startOfflinePractice,next:2)),
    const SizedBox(height:16),PQAction(label:s.tr('إنشاء حساب','Create Account'),outlined:true,onPressed:()=>_navigate(20)),
  ]);
  Widget _avatars()=>_scroll(_stack([
    Text(s.tr('اختر شخصيتك','Choose your avatar'),
      textAlign:TextAlign.center,
      style:Theme.of(context).textTheme.headlineSmall),
    const SizedBox(height:6),
    Text(s.tr('اختر صورة شخصيتك. يعمل حتى دون إنترنت.',
      'Choose your portrait. Available offline.'),
      textAlign:TextAlign.center),
    const SizedBox(height:14),
    PuzzleAvatarPicker(
      selectedId:'${s.player['avatar']??''}',arabic:s.arabic,
      onSelected:(value)=>_perform(()async{
        await s.chooseAvatar(value);
      },next:26),
    ),
  ]));
  Future<void> _confirmAccountLogout() async {
    final confirmed=await showDialog<bool>(context:context,builder:(ctx)=>
      AlertDialog(
        title:Text(s.tr('تسجيل الخروج','Log Out')),
        content:Text(s.tr(
          'تأكيد تسجيل الخروج؟ البازل اللي تم تحميلها على الجهاز هتفضل محفوظة، والمكافآت تعتمد على السيرفر.',
          'Sign out? Puzzles cached on this device remain saved. Rewards are server-authoritative.')),
        actions:[
          TextButton(onPressed:()=>Navigator.pop(ctx,false),
            child:Text(s.tr('إلغاء','Cancel'))),
          FilledButton(onPressed:()=>Navigator.pop(ctx,true),
            child:Text(s.tr('تسجيل الخروج','Log Out'))),
        ],
      ));
    if(confirmed!=true || !mounted)return;
    await _perform(()async{
      await s.logout();
      if(!mounted)return;
      Navigator.of(context).pushAndRemoveUntil(
        MaterialPageRoute(builder:(_)=>ScreenPage(session:s,id:18)),
        (_)=>false);
    });
  }

  Widget _account()=>_scroll(_stack([
    PQCard(child:Column(crossAxisAlignment:CrossAxisAlignment.stretch,children:[
      Text(s.displayName,style:Theme.of(context).textTheme.headlineSmall),
      Text('${s.player['email']??''}'),
      Text('⭐ ${s.stars}    🪙 ${s.coins}'),
    ])),
    _menuItem(Icons.edit,27,s.tr('تعديل الملف','Edit Profile')),
    _menuItem(Icons.face,25,s.tr('اختر شخصية','Choose Avatar')),
    _menuItem(Icons.security,28,s.tr('الخصوصية والأمان','Privacy & Security')),
    _menuItem(Icons.verified_user,40,s.tr('الموافقات','Consents')),
    PQCard(child:PQLanguageSwitcher(
      arabic:s.arabic,onChanged:s.setLanguage)),
    PQAction(
      label:s.tr('تسجيل الخروج','Log Out'),
      outlined:true,onPressed:_confirmAccountLogout),
    if(s.guest)PQAction(
      label:s.tr('إنشاء حساب لحفظ تقدمك','Create an Account'),
      onPressed:()=>_navigate(20)),
    if(s.previousGuestToken!=null)PQAction(
      label:s.tr('دمج تقدم الضيف السابق','Merge Previous Guest Progress'),
      outlined:true,onPressed:()=>_navigate(29)),
  ]));
  Widget _editProfile()=>_scroll(_stack([
    PQSectionTitle(text:s.tr('تعديل الملف الشخصي','Edit Profile')),
    _field(s.tr('اسم العرض','Display Name'),_nameField),
    PQAction(label:s.tr('حفظ الاسم','Save Name'),onPressed:()=>_perform(()async{
      await s.saveProfile({'name':_nameField.text.trim()});
    })),
    _menuItem(Icons.face,25,s.tr('تغيير الشخصية','Change Avatar')),
    PQCard(child:SwitchListTile(value:s.player['visibility']=='public',
      title:Text(s.tr('ملف عام','Public Profile')),
      subtitle:Text(s.tr('الافتراضي خاص','Private by default')),
      onChanged:(v)=>_perform(()async{await s.saveProfile({'visibility':v?'public':'private'});}))),
    PQSectionTitle(text:s.tr('العالم المفضل','Preferred World')),
    for(final world in s.worlds)
      PQCard(child:ListTile(title:Text(localized(obj(world)['title'],s.arabic)),
        selected:s.player['preferred_world']==obj(world)['id'],
        onTap:()=>_perform(()async{await s.saveProfile({'preferred_world':obj(world)['id']});}))),
  ]));
  Widget _guestMerge()=>_scroll(_stack([
    PQCard(child:Text(s.tr('سيُدمج أفضل تقدم ونجوم وإنجازات الضيف مع الحساب. الرصيد النهائي يقرره الخادم دون مضاعفة مكافآت.','The server merges best progress and unique awards without duplicate balances.'))),
    PQAction(label:s.tr('تأكيد دمج التقدم','Confirm Smart Merge'),onPressed:s.previousGuestToken==null?null:
      ()=>_perform(s.mergeGuest,next:2)),
    const SizedBox(height:10),PQAction(label:s.tr('لاحقًا','Later'),outlined:true,onPressed:_home),
  ]));
  Future<bool> _reauth() async {
    if(s.guest){_notice(s.tr('التسجيل مطلوب','Registration required'));return false;}
    final method=await showDialog<String>(context:context,builder:(ctx)=>PuzzleDialog(
      title:Text(s.tr('إعادة التحقق من الهوية','Confirm your identity')),
      content:Text(s.tr('اختر كلمة المرور أو رمز تحقق عبر البريد الإلكتروني.','Use your password or an email verification code.')),
      actions:[TextButton(onPressed:()=>Navigator.pop(ctx),child:Text(s.tr('إلغاء','Cancel'))),
        TextButton(onPressed:()=>Navigator.pop(ctx,'password'),child:Text(s.tr('كلمة المرور','Password'))),
        FilledButton(onPressed:()=>Navigator.pop(ctx,'otp'),child:Text(s.tr('رمز البريد الإلكتروني','Email OTP')))],
    ));
    if(method==null)return false;
    final field=TextEditingController();
    try {
      Map<String,dynamic>? challenge;
      if(method=='otp')challenge=await s.api.post('account/reauth/request',{},false);
      if(!mounted)return false;
      final result=await showDialog<String>(context:context,builder:(ctx)=>PuzzleDialog(
        title:Text(method=='otp'?s.tr('رمز البريد','Email OTP'):s.tr('كلمة المرور','Password')),
        content:TextField(controller:field,obscureText:method!='otp',
          keyboardType:method=='otp'?TextInputType.number:TextInputType.text,
          maxLength:method=='otp'?6:null,
          inputFormatters:method=='otp'?[FilteringTextInputFormatter.digitsOnly]:null,
          decoration:InputDecoration(labelText:method=='otp'?'OTP':s.tr('كلمة المرور','Password'))),
        actions:[TextButton(onPressed:()=>Navigator.pop(ctx),child:Text(s.tr('إلغاء','Cancel'))),
          FilledButton(onPressed:()=>Navigator.pop(ctx,field.text),child:Text(s.tr('تأكيد','Verify')))],
      ));
      if(result==null)return false;
      if(method=='otp'){
        await s.api.post('account/reauth/verify',{
          'challenge_id':'${challenge?['challenge_id']}','code':result,
        },false);
      } else {await s.api.post('account/reauth',{'password':result},false);}
      return true;
    }catch(e){_notice(_errorText(e));return false;}
    finally{field.dispose();}
  }
  Future<void> _changeEmail() async {
    if(!await _reauth() || !mounted){return;}
    final address=TextEditingController();
    final newEmail=await showDialog<String>(context:context,builder:(ctx)=>PuzzleDialog(
      title:Text(s.tr('البريد الإلكتروني الجديد','New email address')),
      content:TextField(controller:address,keyboardType:TextInputType.emailAddress,
        decoration:InputDecoration(labelText:s.tr('البريد الجديد','New email'))),
      actions:[TextButton(onPressed:()=>Navigator.pop(ctx),child:Text(s.tr('إلغاء','Cancel'))),
        FilledButton(onPressed:()=>Navigator.pop(ctx,address.text.trim()),child:Text(s.tr('إرسال OTP','Send OTP')))],
    ));
    address.dispose();
    if(newEmail==null||!newEmail.contains('@'))return;
    try {
      final request=await s.api.post('account/email/request',{'new_email':newEmail});
      if(!mounted)return;
      final code=TextEditingController();
      final confirmed=await showDialog<String>(context:context,builder:(ctx)=>PuzzleDialog(
        title:Text(s.tr('تحقق من بريدك الجديد','Verify your new email')),
        content:TextField(controller:code,keyboardType:TextInputType.number,
          maxLength:6,inputFormatters:[FilteringTextInputFormatter.digitsOnly],
          decoration:InputDecoration(labelText:s.tr('رمز التحقق','OTP'))),
        actions:[TextButton(onPressed:()=>Navigator.pop(ctx),child:Text(s.tr('إلغاء','Cancel'))),
          FilledButton(onPressed:()=>Navigator.pop(ctx,code.text),child:Text(s.tr('تأكيد','Confirm')))],
      ));
      code.dispose();
      if(confirmed==null||confirmed.length!=6)return;
      await s.api.post('account/email/confirm',{
        'challenge_id':'${request['challenge_id']}','code':confirmed,
      });
      await s.refreshPlayer();
      _notice(s.tr('تم تحديث البريد الإلكتروني','Email changed successfully'));
    } catch(e){_notice(_errorText(e));}
  }
  Widget _privacy()=>_scroll(_stack([
    PQSectionTitle(text:s.tr('الخصوصية والأمان','Privacy & Security')),
    PQCard(child:SwitchListTile(value:s.player['visibility']=='public',
      title:Text(s.tr('إظهار النتائج في الترتيب العام','Public Leaderboard Profile')),
      onChanged:(v)=>_perform(()async{await s.saveProfile({'visibility':v?'public':'private'});}))),
    PQAction(label:s.tr('تغيير البريد الإلكتروني','Change Email'),outlined:true,onPressed:_changeEmail),
    if(PuzzleAdPolicy.instance.privacyOptionsRequired)
      PQAction(label:s.tr('إعدادات خصوصية الإعلانات','Ad Privacy Choices'),
        outlined:true,onPressed:()=>_perform(()async{
          await PuzzleAdPolicy.instance.showPrivacyOptions();
        })),
    PQSectionTitle(text:s.tr('الأجهزة المسجل دخولها','Signed-in Devices')),
    _dataInlineDevices(),
    PQAction(label:s.tr('تسجيل خروج بقية الأجهزة','Log Out Other Devices'),outlined:true,onPressed:()=>_perform(()async{
      if(!await _reauth())return;
      await s.mutate('account/devices/revoke',{'others':true,'confirm':true});_reload('account/devices');
    })),
    PQSectionTitle(text:s.tr('تصدير بياناتي','Export My Data')),
    PQAction(label:s.tr('طلب تصدير البيانات ZIP','Request Data Export ZIP'),outlined:true,onPressed:()=>_perform(()async{
      if(!await _reauth())return;
      await s.mutate('account/exports');_reload('account/exports');
    })),
    _exportList(),
    const SizedBox(height:16),_menuItem(Icons.delete_forever,30,s.tr('حذف الحساب','Delete Account')),
  ]));
  Widget _dataInlineDevices()=>_data('account/devices',(data)=>Column(children:[
    for(final d in arr(data['devices']))PQCard(child:ListTile(
      leading:Icon(obj(d)['is_current']==true?Icons.phone_iphone:Icons.devices,color:PQColors.gold),
      title:Text('${obj(d)['device_name']??obj(d)['platform']}'),
      subtitle:Text('${obj(d)['last_activity_at']??''}'),
      trailing:obj(d)['is_current']==true?Text(s.tr('هذا الجهاز','Current')):
        IconButton(icon:const Icon(Icons.logout),onPressed:()=>_perform(()async{
          if(!await _reauth())return;
          await s.mutate('account/devices/revoke',{'token_id':obj(d)['id'],'confirm':true});
          _reload('account/devices');
        })),
    )),
  ]));
  Widget _exportList()=>_data('account/exports',(data)=>Column(children:[
    for(final x in arr(data['exports']))PQCard(child:ListTile(
      leading:const Icon(Icons.archive_outlined),title:Text('${obj(x)['state']}'),
      subtitle:Text('${obj(x)['created_at']}'),
      // Bearer-authenticated download stays in the app; a system share sheet
      // is the only way to export its temporary ZIP to a user-chosen location.
      trailing:obj(x)['state']=='ready'?IconButton(
        icon:const Icon(Icons.download_for_offline),
        tooltip:s.tr('تنزيل ملف البيانات','Download personal data'),
        onPressed:()=>_downloadExport('${obj(x)['id']}'),
      ):const Icon(Icons.schedule),
    )),
    if(arr(data['exports']).isEmpty)Text(s.tr('لا توجد طلبات تصدير','No export requests')),
  ]));
  Future<void> _downloadExport(String id) async {
    try {
      final contents=await s.api.downloadPrivateZip(id);
      final temp=await getTemporaryDirectory();
      final file=File('${temp.path}/PuzzleQuest-personal-data-$id.zip');
      await file.writeAsBytes(contents,flush:true);
      try {
        await SharePlus.instance.share(ShareParams(
          files:[XFile(file.path,mimeType:'application/zip')],
          subject:'PuzzleQuest personal data export',
        ));
      } finally {
        if(await file.exists())await file.delete();
      }
      // The user chooses the export destination; no public URL contains a token.
    }catch(e){_notice(_errorText(e));}
  }
  Widget _deleteAccount()=>_scroll(_stack([
    const Icon(Icons.warning_amber_rounded,color:Colors.orange,size:76),
    PQCard(child:Text(s.tr('بعد التأكيد تُلغى الجلسات وتبدأ فترة استرجاع مدتها 30 يومًا، ثم يبدأ الحذف النهائي وفق السياسة القانونية.','After confirmation sessions are revoked; a 30-day recovery period applies before deletion.'))),
    PQAction(label:s.tr('طلب حذف حسابي','Request Account Deletion'),onPressed:()=>_perform(()async{
      if(!await _reauth() || !mounted){return;}
      final confirm=await showDialog<bool>(context:context,builder:(ctx)=>PuzzleDialog(
        title:Text(s.tr('تأكيد نهائي','Final Confirmation')),
        content:Text(s.tr('هل أنت متأكد من حذف الحساب؟','Are you sure you want to delete your account?')),
        actions:[TextButton(onPressed:()=>Navigator.pop(ctx,false),child:Text(s.tr('إلغاء','Cancel'))),
          FilledButton(onPressed:()=>Navigator.pop(ctx,true),child:Text(s.tr('تأكيد الحذف','Delete')))],
      ));
      if(confirm==true){
        await s.api.post('account/deletion',{'confirmation':'DELETE','confirm':true});
        await s.logoutLocalAfterRevocation();
        if(mounted){Navigator.of(context).pushAndRemoveUntil(
          MaterialPageRoute(builder:(_)=>ScreenPage(session:s,id:18)),(_)=>false);}
      }
    })),
  ]));
  Widget _tutorial() {
    final steps = [
      (s.tr('حرّك القطع', 'Move the pieces'), s.tr('اسحب القطعة إلى موضعها الصحيح على اللوحة.',
        'Drag the piece to its correct place on the board.')),
      (s.tr('راقب الوقت', 'Watch the timer'), s.tr('يمكنك إيقاف اللعب مؤقتًا من قائمة الإيقاف.',
        'You can pause the game from the pause menu.')),
      (s.tr('أكمل الصورة', 'Complete the picture'), s.tr('تظهر المكافآت بعد تأكيد الخادم.',
        'Rewards appear after server confirmation.')),
    ];
    final (title, note) = steps[_tutorialStep];
    return _scroll(_stack([
      const SizedBox(height: 24),
      Text(title, textAlign: TextAlign.center, style: Theme.of(context).textTheme.headlineSmall),
      const SizedBox(height: 20),
      ClipRRect(borderRadius: BorderRadius.circular(16), child: Image.asset(
        'assets/design/ui/tutorial/tutorial_${_tutorialStep + 1}.png',
        height: 208, fit: BoxFit.contain, excludeFromSemantics: true)),
      const SizedBox(height: 16),
      _previewPanel(minHeight: 88, child: Text(note)),
      const SizedBox(height: 24),
      PQAction(label: _tutorialStep == steps.length - 1 ? s.tr('فهمت', 'Got it') : s.tr('التالي', 'Next'),
        onPressed: () {
          if (_tutorialStep == steps.length - 1) {
            Navigator.maybePop(context);
          } else {
            setState(() => _tutorialStep++);
          }
        }),
      TextButton(onPressed: () => Navigator.maybePop(context), child: Text(s.tr('تخطي', 'Skip'))),
    ]));
  }
  Widget _support()=>_data('support/tickets',(data)=>_scroll(_stack([
    PQSectionTitle(text:s.tr('المساعدة والدعم','Help & Support')),
    const PQCard(child:Text('info@50sols.com')),
    DropdownButtonFormField<String>(initialValue:_supportCategory,
      decoration:InputDecoration(labelText:s.tr('نوع المشكلة','Issue category')),
      items:[
        DropdownMenuItem(value:'account_login',child:Text(s.tr('الحساب وتسجيل الدخول','Account & Login'))),
        DropdownMenuItem(value:'gameplay_progress',child:Text(s.tr('اللعب والتقدم','Gameplay & Progress'))),
        DropdownMenuItem(value:'rewards_points',child:Text(s.tr('المكافآت والنقاط','Rewards & Points'))),
        DropdownMenuItem(value:'ads',child:Text(s.tr('الإعلانات','Ads'))),
        DropdownMenuItem(value:'privacy_data',child:Text(s.tr('الخصوصية والبيانات','Privacy & Data'))),
        DropdownMenuItem(value:'technical_issue',child:Text(s.tr('مشكلة تقنية','Technical Issue'))),
        DropdownMenuItem(value:'other',child:Text(s.tr('أخرى','Other'))),
      ],onChanged:(v)=>setState(()=>_supportCategory=v??'technical_issue')),
    _field(s.tr('عنوان المشكلة','Issue title'),_titleField),
    _field(s.tr('وصف المشكلة','Description'),_descriptionField,lines:4),
    PQAction(label:_supportAttachment==null
       ? s.tr('إضافة صورة اختيارية','Attach optional image')
       : s.tr('تم اختيار الصورة • تغيير','Image selected • change'),
      outlined:true,onPressed:()async{
        try{
          final image=await picker.ImagePicker().pickImage(
            source:picker.ImageSource.gallery,imageQuality:78,maxWidth:1280,maxHeight:1280);
          if(image!=null && mounted)setState(()=>_supportAttachment=image);
        }catch(e){_notice(_errorText(e));}
      }),
    PQAction(label:s.tr('إرسال طلب دعم','Submit Support Ticket'),onPressed:()=>_perform(()async{
      final attachment=_supportAttachment;
      await s.api.multipartSupport(fields:{
        'category':_supportCategory,'title':_titleField.text.trim(),
        'description':_descriptionField.text.trim(),
      },image:await attachment?.readAsBytes(),filename:attachment?.name);
      _titleField.clear();_descriptionField.clear();_supportAttachment=null;
      _reload('support/tickets');
    })),
    PQSectionTitle(text:s.tr('طلبات الدعم الخاصة بي','My Support Requests')),
    for(final item in arr(data['data']))PQCard(child:ListTile(
      title:Text('${obj(item)['title']}'),subtitle:Text('${obj(item)['state']}'),
      onTap:()=>_showTicket('${obj(item)['id']}'),
    )),
  ])));
  Future<void> _showTicket(String id) async {
    final reply=TextEditingController();
    try{
      final result=await s.api.get('support/tickets/$id');
      if(!mounted)return;
      final canReply=obj(result['ticket'])['state']!='closed';
      final replyText=await showDialog<String>(context:context,builder:(ctx)=>PuzzleDialog(
        title:Text('${obj(result['ticket'])['title']}'),
        content:SizedBox(width:450,child:SingleChildScrollView(child:Column(
          mainAxisSize:MainAxisSize.min,crossAxisAlignment:CrossAxisAlignment.stretch,children:[
          Text('${obj(result['ticket'])['description']}'),
          for(final item in arr(result['replies']))PQCard(child:Text('${obj(item)['body']}')),
          if(canReply)TextField(controller:reply,minLines:2,maxLines:4,
            decoration:InputDecoration(labelText:s.tr('الرد على التذكرة','Reply to ticket'))),
        ]))),
        actions:[TextButton(onPressed:()=>Navigator.pop(ctx),child:Text(s.tr('إغلاق','Close'))),
          if(canReply)FilledButton(onPressed:()=>Navigator.pop(ctx,reply.text),
            child:Text(s.tr('إرسال رد','Send reply')))],
      ));
      if(replyText!=null&&replyText.trim().isNotEmpty){
        await s.mutate('support/tickets/$id/reply',{'body':replyText.trim()});
        _reload('support/tickets');
      }
    }catch(e){_notice(_errorText(e));}
    finally{reply.dispose();}
  }
  Widget _statusScreen({
    required String art, required String message, required String notice,
    required String actionLabel, required VoidCallback action,
    String? secondaryLabel, VoidCallback? secondary,
  }) => LayoutBuilder(builder: (context, bounds) {
    final compact = bounds.maxHeight < 640;
    return SingleChildScrollView(
      padding: const EdgeInsets.symmetric(horizontal: 24, vertical: 16),
      child: Center(child: ConstrainedBox(
        constraints: BoxConstraints(maxWidth: 326, minHeight: math.max(0.0, bounds.maxHeight - 32)),
        child: Column(mainAxisAlignment: MainAxisAlignment.spaceBetween,
          crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
              SizedBox(height: compact ? 28 : 116),
              _authArt(art),
              SizedBox(height: compact ? 18 : 54),
              Text(message, textAlign: TextAlign.center,
                style: Theme.of(context).textTheme.headlineSmall?.copyWith(fontWeight: FontWeight.bold)),
              const SizedBox(height: 16),
              _previewPanel(minHeight: 64, child: Text(notice, textAlign: TextAlign.center)),
              const SizedBox(height: 24),
            ]),
            Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
              PQAction(label: actionLabel, onPressed: action),
              if (secondaryLabel != null) Padding(
                padding: const EdgeInsets.only(top: 8),
                child: TextButton(onPressed: secondary, child: Text(secondaryLabel)),
              ),
            ]),
          ]),
      )),
    );
  });

  Widget _connection() => _statusScreen(
    art: 'cloud',
    message: s.tr('انقطع الاتصال', 'Connection lost'),
    notice: s.tr('تقدمك المحلي محفوظ. المكافآت المعلّقة تحتاج تأكيد الخادم.',
      'Local progress is saved. Pending rewards require server confirmation.'),
    actionLabel: s.tr('إعادة المحاولة', 'Retry'),
    action: () {
      if (widget.extra['startup'] == true) {
        unawaited(s.initialize());
      } else {
        unawaited(_perform(s.refreshCatalog));
      }
    },
    secondaryLabel: s.authenticated && s.levels.isNotEmpty
        ? s.tr('عرض المراحل المحفوظة', 'View cached levels') : null,
    secondary: () => _navigate(3),
  );

  Widget _adUnavailable() => _statusScreen(
    art: 'video',
    message: s.tr('الفيديو غير متاح', 'Video unavailable'),
    notice: s.tr('تقدمك محفوظ. لم تُخصم عملات أو تُضف مكافأة.',
      'Your progress is saved. No coins were charged and no reward was granted.'),
    actionLabel: s.tr('متابعة اللعب', 'Continue playing'),
    action: () => Navigator.maybePop(context),
  );

  Widget _systemStates() => _statusScreen(
    art: 'info',
    message: s.tr('المحتوى غير متاح حاليًا', 'Content is unavailable'),
    notice: s.tr('جرّب العودة إلى الشاشة السابقة أو استكشف المراحل المتاحة.',
      'Return to the previous screen or explore the available levels.'),
    actionLabel: s.tr('استكشف المراحل', 'Explore levels'),
    action: () => _navigate(3),
  );

  bool _push=false,_promotionalPush=false,_personalizedAds=false,_consentLoaded=false;
  String _pushRegistrationLabel(){
    switch(s.pushRegistrationState){
      case 'registered':return s.tr(
        '✅ الجهاز مُسجّل لاستقبال Push', '✅ This device is registered for Push');
      case 'build_not_configured':return s.tr(
        'هذه النسخة غير مهيّأة لـ Firebase Push. يلزم APK جديد بإعداد Firebase صحيح؛ تسجيل الدخول أو الموافقة وحدهما لا يكفيان.',
        'This APK has no Firebase Push configuration. A correctly configured app build is required; signing in or allowing alerts alone cannot register a device.');
      case 'login_required':return s.tr('سجّل الدخول لربط الجهاز بحسابك.',
        'Sign in to link this device to your account.');
      case 'os_permission_missing':return s.tr(
        'إذن الإشعارات مرفوض في إعدادات الهاتف.',
        'Notification permission is disabled in system settings.');
      case 'fcm_token_unavailable':return s.tr(
        'Firebase لم يُرجع رمزًا للجهاز. تحقق من اتصال الإنترنت وإعداد Firebase.',
        'Firebase did not provide a device token. Check connectivity and Firebase configuration.');
      case 'registration_failed':return s.tr(
        'تعذّر ربط الجهاز بالسيرفر. تحقق من الإنترنت وإعداد Firebase وحاول مجددًا.',
        'Could not register this device with the server. Check connectivity and Firebase, then retry.');
      case 'consent_off':return s.tr(
        'الإشعارات معطّلة باختيارك.', 'Notifications are disabled by your choice.');
      default:return s.tr(
        'لم يتم تسجيل جهاز Push بعد.', 'No Push device has been registered yet.');
    }
  }
  Widget _consent(){
    if(!PushService.enabledInBuild){
      // AdMob QA units are nonpersonalized demo requests. Do not expose
      // Push controls, request OS permission, or submit consent to the
      // production account from this separate test-signed application.
      return _scroll(_stack([
        PQSectionTitle(text:s.tr('الموافقة على الخصوصية','Privacy Consent')),
        PQCard(child:Text(s.tr(
          'دي نسخة QA منفصلة، وإشعارات الهاتف فيها غير مفعّلة لأن Firebase التجريبي مش مرتبط بالتطبيق. لتفعيل إشعارات الجهاز استخدم تحديث PuzzleQuest الأصلي من Google Play، وافتح «خيارات الخصوصية» ووافق على الإشعارات. نسخة QA لا تغيّر موافقتك المحفوظة.',
          'This separate QA app has no real Firebase Push configuration. To receive device alerts, use the original Google Play build with Firebase configured and explicitly enable notifications in Privacy Consent. QA does not change your saved consent.'))),
        PQAction(label:s.tr('عرض إشعارات صندوق الوارد','View in-game inbox'),
          icon:Icons.notifications_none_rounded,
          onPressed:()=>_navigate(35)),
      ]));
    }
    if(!_consentLoaded){
      final prefs=obj(s.player['preferences']);
      _push=prefs['push']==true;
      _promotionalPush=prefs['promotional_push']==true;
      _personalizedAds=prefs['personalized_ads']==true;
      _consentLoaded=true;
    }
    return _scroll(_stack([
    PQSectionTitle(text:s.tr('الموافقة على الخصوصية','Privacy Consent')),
    PQCard(child:SwitchListTile(title:Text(s.tr('الإشعارات الاختيارية','Optional notifications')),
      value:_push,onChanged:(v)=>setState(()=>_push=v))),
    PQCard(child:SwitchListTile(
      title:Text(s.tr('عروض وصور العوالم الجديدة (اختياري)',
        'New world previews and promotional alerts (optional)')),
      subtitle:Text(s.tr('موافقة منفصلة يمكن إلغاؤها من هنا',
        'Separate consent; disable at any time')),
      value:_push && _promotionalPush,
      onChanged:_push?(v)=>setState(()=>_promotionalPush=v):null)),
    PQCard(child:SwitchListTile(title:Text(s.tr('إعلانات مخصصة','Personalized ads')),
      value:_personalizedAds,onChanged:(v)=>setState(()=>_personalizedAds=v))),
    PQCard(child:Column(crossAxisAlignment:CrossAxisAlignment.stretch,children:[
      Text(s.tr('حالة تسجيل الجهاز للإشعارات','Push device registration status'),
        style:const TextStyle(fontWeight:FontWeight.bold)),
      const SizedBox(height:8),
      Text(_pushRegistrationLabel()),
      if(s.authenticated && !s.offline && _push &&
          s.pushRegistrationState!='registered' &&
          s.pushRegistrationState!='build_not_configured')
        PQAction(label:s.tr('إعادة محاولة تسجيل الجهاز','Retry device registration'),
          onPressed:()=>_perform(()async{
            final registered=await s.retryPushRegistration();
            if(mounted)setState((){});
            _notice(registered
              ?s.tr('تم تسجيل الجهاز لاستقبال الإشعارات.','Device registered for Push.')
              :_pushRegistrationLabel());
          })),
    ])),
    PQCard(child:Text(s.tr('التتبع والتسويق والتحليلات غير الضرورية مغلقة افتراضيًا.','Non-essential tracking, marketing and analytics are off by default.'))),
    PQAction(label:s.tr('حفظ الخيارات','Save Choices'),onPressed:()=>_perform(()async{
      final requested=_push;
      final granted=await s.setNotificationChoice(requested,
          personalizedAds:_personalizedAds,promotionalPush:_promotionalPush);
      if(mounted)setState((){
          _push=granted;
          if(!granted)_promotionalPush=false;
        });
      if(requested && !granted) _notice(s.tr(
        'الإشعارات غير مسموحة على الجهاز. يمكنك تغييرها من إعدادات الهاتف.',
        'Notifications are disabled on this device. You can change this in system settings.'));
      else if(requested && s.pushRegistrationState!='registered')
        _notice(_pushRegistrationLabel());
      else _notice(s.tr('تم حفظ اختياراتك.','Your choices were saved.'));
    })),
  ]));
  }
  void _notice(String text) {
    if (mounted) unawaited(showPuzzleMessage(context, text));
  }
  void _successNotice(String message) {
    if(!mounted)return;
    ScaffoldMessenger.maybeOf(context)?.showSnackBar(SnackBar(
      backgroundColor:const Color(0xFF187A38),
      content:Row(children:[
        const Icon(Icons.check_circle_rounded,color:Colors.white),
        const SizedBox(width:8),
        Expanded(child:Text(message,style:const TextStyle(color:Colors.white))),
      ]),
    ));
  }
}


class _HomePlayShine extends StatefulWidget {
  const _HomePlayShine({required this.enabled, required this.child});

  final bool enabled;
  final Widget child;

  @override
  State<_HomePlayShine> createState() => _HomePlayShineState();
}

class _HomePlayShineState extends State<_HomePlayShine> with SingleTickerProviderStateMixin {
  late final AnimationController _sweep = AnimationController(
    vsync: this, duration: const Duration(seconds: 4),
  );

  @override
  void initState() {
    super.initState();
    if (widget.enabled) _sweep.repeat();
  }

  @override
  void didUpdateWidget(covariant _HomePlayShine oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (widget.enabled == oldWidget.enabled) return;
    if (widget.enabled) {
      _sweep.repeat();
    } else {
      _sweep.stop();
    }
  }

  @override
  void dispose() {
    _sweep.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    if (!widget.enabled) return widget.child;
    return Stack(children: [
      widget.child,
      Positioned.fill(child: IgnorePointer(child: Padding(
        padding: const EdgeInsets.all(4),
        child: ClipRRect(borderRadius: BorderRadius.circular(22),
          child: AnimatedBuilder(animation: _sweep, builder: (context, _) {
            final progress = (_sweep.value / .38).clamp(0.0, 1.0);
            return FractionalTranslation(
              translation: Offset((progress * 1.5 - .75).toDouble(), 0),
              child: const DecoratedBox(decoration: BoxDecoration(
                gradient: LinearGradient(
                  begin: Alignment(-1, -.7), end: Alignment(1, .7),
                  colors: [Colors.transparent, Colors.transparent, Color(0x65FFFFFF),
                    Colors.transparent, Colors.transparent],
                  stops: [0, .42, .5, .58, 1],
                ),
              )),
            );
          }),
        ),
      ))),
    ]);
  }
}



class _CachedCategoryArtwork extends StatefulWidget {
  const _CachedCategoryArtwork({super.key,required this.entry});
  final Map<String,dynamic> entry;
  @override State<_CachedCategoryArtwork> createState()=>_CachedCategoryArtworkState();
}
class _CachedCategoryArtworkState extends State<_CachedCategoryArtwork>{
  final _store=StudioArtworkStore();
  late final _image=_store.fileFor(widget.entry);
  @override void dispose(){_store.dispose();super.dispose();}
  @override Widget build(BuildContext context)=>FutureBuilder(future:_image,builder:(_,snapshot){
    final file=snapshot.data;
    return file==null?Image.asset('assets/branding/logo.png',fit:BoxFit.contain):
      Image.file(file,fit:BoxFit.cover,gaplessPlayback:true);
  });
}
