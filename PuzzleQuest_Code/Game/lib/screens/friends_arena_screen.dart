import 'dart:async';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:share_plus/share_plus.dart';
import '../core/models.dart';
import '../core/session.dart';
import '../core/theme.dart';

/// Challenge invitation is independent of the stage unlock state: the server
/// verifies published content, the accepted friendship and the pinned revision.
Future<bool> showFriendChallengePicker(BuildContext context,
    PuzzleSession session,LevelSpec level) async {
  if(!session.authenticated||session.guest||session.offline){
    ScaffoldMessenger.of(context).showSnackBar(SnackBar(content:Text(session.tr(
      'سجل حسابًا مؤكدًا واتصل بالإنترنت لتحدي الأصدقاء.',
      'Sign in to a verified account and connect to challenge friends.'))));
    return false;
  }
  try {
    final data=await session.api.get('social/friends');
    if(!context.mounted)return false;
    final friends=arr(data['friends']).map(obj).toList();
    if(friends.isEmpty){
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content:Text(
        session.tr('أضف صديقًا أولًا من ساحة الأصدقاء.',
          'Add a friend in Friends Arena first.'))));
      return false;
    }
    int selected=number(friends.first['player_id']);
    String mode='live';
    final chosen=await showModalBottomSheet<Map<String,dynamic>>(
      context:context,isScrollControlled:true,showDragHandle:true,
      builder:(sheet)=>StatefulBuilder(builder:(sheet,update)=>SafeArea(
        child:Padding(padding:const EdgeInsets.all(18),child:Column(
          mainAxisSize:MainAxisSize.min,crossAxisAlignment:CrossAxisAlignment.stretch,
          children:[
            Text(session.tr('⚔️ تحدي صديق','⚔️ Challenge a friend'),
              style:Theme.of(sheet).textTheme.titleLarge),
            const SizedBox(height:10),
            Text('${session.tr('المرحلة','Stage')}: ${localized(level.title,session.arabic)} ( ${level.code} )'),
            const SizedBox(height:12),
            DropdownButtonFormField<int>(
              initialValue:selected,isExpanded:true,
              decoration:InputDecoration(labelText:session.tr('اختر صديقًا','Select friend')),
              items:[for(final f in friends)DropdownMenuItem(
                value:number(f['player_id']),
                child:Text('${f['name']} ${f['online']==true?'🟢':'⚪'}',
                  overflow:TextOverflow.ellipsis))],
              onChanged:(v){if(v!=null)update(()=>selected=v);}),
            const SizedBox(height:12),
            Wrap(spacing:8,children:[
              ChoiceChip(label:Text(session.tr('غير متزامن (48 ساعة)','Async (48 hours)')),
                selected:mode=='async',onSelected:(_)=>update(()=>mode='async')),
              ChoiceChip(label:Text(session.tr('مباشر (60 ثانية للتجهيز)','Live (60s setup)')),
                selected:mode=='live',onSelected:(_)=>update(()=>mode='live')),
            ]),
            const SizedBox(height:10),
            Text(session.tr('نفس قطع البازل ونفس الوقت للطرفين. بدون مساعدات أو إعلانات أثناء المنافسة.',
              'Same puzzle revision and clock for both. No boosters or rewarded ads during challenges.'),
              style:Theme.of(sheet).textTheme.bodySmall),
            const SizedBox(height:12),
            FilledButton.icon(onPressed:()=>Navigator.pop(sheet,{
              'friend_user_id':selected,'mode':mode,
            }),icon:const Icon(Icons.sports_esports),
              label:Text(session.tr('إرسال التحدي','Send challenge'))),
          ],
        )),
      )));
    if(chosen==null)return false;
    final reply=await session.api.post('social/challenges',{
      ...chosen,'level_id':level.id,
    });
    if(context.mounted)ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(content:Text(reply['id']!=null?session.tr(
        'تم إرسال التحدي؛ في انتظار قبول صديقك.',
        'Challenge sent. Waiting for your friend to accept.'):
        session.tr('تعذر إرسال التحدي','Could not send challenge'))));
    return reply['id']!=null;
  }catch(e){
    if(context.mounted)ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(content:Text('${session.tr('تعذر إرسال التحدي','Challenge failed')}: $e')));
    return false;
  }
}

class FriendsArenaScreen extends StatefulWidget {
  const FriendsArenaScreen({super.key,required this.session,
    required this.onPlay,required this.onSelectStage,this.initialFriendCode});
  final PuzzleSession session;
  final String? initialFriendCode;
  final void Function(String challengeId,String levelId,String mode) onPlay;
  final void Function(LevelSpec level) onSelectStage;
  @override State<FriendsArenaScreen> createState()=>_FriendsArenaScreenState();
}
class _FriendsArenaScreenState extends State<FriendsArenaScreen> {
  Map<String,dynamic> _me={},_friends={},_challenges={};
  bool _loading=true,_acting=false,_refreshing=false;
  String? _error,_bearer;
  int _identityEpoch=0;
  bool _revoked=false;
  bool _current(int epoch,String? bearer)=>mounted&&epoch==_identityEpoch&&s.api.token==bearer&&!s.reauthenticationRequired;
  void _identityChanged(){
    if(_bearer==s.api.token&&_revoked==s.reauthenticationRequired)return;
    _bearer=s.api.token;_revoked=s.reauthenticationRequired;_identityEpoch++;
    if(!mounted)return;
    setState((){_me={};_friends={};_challenges={};_error=null;_loading=true;_id.clear();});
    unawaited(_reload());
  }
  final _id=TextEditingController();
  PuzzleSession get s=>widget.session;
  @override void initState(){
    super.initState();
    _bearer=s.api.token;_revoked=s.reauthenticationRequired;s.addListener(_identityChanged);
    if(widget.initialFriendCode!=null)_id.text=widget.initialFriendCode!;
    unawaited(_reload());
    s.scheduler.register(this,'arena',seconds:()=>(s.visibleRefreshSeconds~/6).clamp(10,30).toInt(),
      enabled:()=>mounted&&s.foreground&&(ModalRoute.of(context)?.isCurrent??true)&&!_acting&&!_loading&&!s.offline,
      run:()=>_reload(silent:true,background:true));
  }
  @override void dispose(){s.removeListener(_identityChanged);s.scheduler.remove(this);_id.dispose();super.dispose();}
  Future<void> _reload({bool silent=false,bool background=false}) async {
    if(_refreshing||!mounted)return;
    _refreshing=true;
    final bearer=s.api.token,epoch=_identityEpoch;
    if(!silent&&_me.isEmpty)setState(()=>_loading=true);
    try {
      if(!s.authenticated||s.guest||s.offline||s.reauthenticationRequired){
        if(mounted)setState((){_error=s.tr(
          'تحتاج حسابًا مؤكدًا واتصال إنترنت لعرض الأصدقاء.',
          'A verified account and internet connection are required.');_loading=false;});
        return;
      }
      final responses=await Future.wait([
        s.api.get('social/me',background:background),s.api.get('social/friends',background:background),s.api.get('social/challenges',background:background)]);
      if(_current(epoch,bearer))setState((){
        _me=responses[0];_friends=responses[1];_challenges=responses[2];
        _loading=false;_error=null;
      });
      // The app-wide live feed is the single owner of invitation dialogs
      // and automatic navigation. This screen only renders fresh snapshots.
     }catch(e){if(_current(epoch,bearer)&&!background)setState(() { _loading=false;_error='$e'; });}
    finally{_refreshing=false;if(mounted&&epoch!=_identityEpoch)unawaited(_reload());}
  }
  Future<void> _act(Future<Map<String,dynamic>> Function() call) async {
    if(_acting||!s.authenticated||s.reauthenticationRequired||s.offline)return;
    final bearer=s.api.token,epoch=_identityEpoch;
    setState(()=>_acting=true);
    try{await call();if(_current(epoch,bearer))await _reload(silent:true);}
    catch(e){if(_current(epoch,bearer))ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(content:Text('${s.tr('تعذر تنفيذ الطلب','Action failed')}: $e')));}
    finally{if(mounted)setState(()=>_acting=false);}
  }
  Widget _panel(String title,Widget child)=>Container(
    margin:const EdgeInsets.only(bottom:12),
    padding:const EdgeInsets.all(14),
    decoration:BoxDecoration(
      gradient:const LinearGradient(colors:[Color(0xFF4B236F),Color(0xFF24144C)]),
      borderRadius:BorderRadius.circular(18),
      border:Border.all(color:PQColors.gold.withValues(alpha:.6))),
    child:Column(crossAxisAlignment:CrossAxisAlignment.stretch,children:[
      Text(title,style:const TextStyle(color:PQColors.gold,
        fontSize:18,fontWeight:FontWeight.w900)),
      const SizedBox(height:10),child,
    ]));
  Widget _avatar(Map<String,dynamic> player)=>CircleAvatar(
    backgroundColor:const Color(0xFF7746B4),
    child:Text('${player['name']??'?'}'.isNotEmpty
      ?'${player['name']}'.substring(0,1).toUpperCase():'?'));
  Widget _tag(bool online)=>Text(online?s.tr('متصل','Online'):s.tr('غير متصل','Offline'),
    style:TextStyle(fontSize:11,fontWeight:FontWeight.bold,
      color:online?const Color(0xFF56E486):PQColors.muted));
  Future<void> _chooseLiveStage(Map<String,dynamic> friend) async {
    if(_acting||s.offline)return;
    final bearer=s.api.token,epoch=_identityEpoch;
    final friendId=number(friend['player_id']);
    if(friendId<=0)return;
    final worlds=s.worlds.map(obj).where((w)=>w['published']==true).toList();
    worlds.sort((a,b)=>number(a['position']).compareTo(number(b['position'])));
    final available=s.levels.where((l)=>l.published&&l.downloadable).toList();
    final selected=await showModalBottomSheet<LevelSpec>(
      context:context,isScrollControlled:true,showDragHandle:true,
      builder:(sheet){
        String? worldId;
        return StatefulBuilder(builder:(sheet,update){
          final candidates=available.where((l)=>l.worldId==worldId).toList();
          return SafeArea(child:FractionallySizedBox(heightFactor:.75,child:Column(
            children:[
              Padding(padding:const EdgeInsets.all(12),child:Text(
                '${s.tr('تحدي مباشر مع','Live challenge with')} ${friend['name']}',
                style:Theme.of(sheet).textTheme.titleLarge)),
              if(worldId!=null)ListTile(leading:const Icon(Icons.arrow_back),
                title:Text(s.tr('العودة للعوالم','Back to worlds')),
                onTap:()=>update(()=>worldId=null)),
              Expanded(child:ListView(
                children:worldId==null?[
                  for(final world in worlds)
                    ListTile(title:Text(localized(world['title'],s.arabic)),
                      subtitle:Text('${available.where((l)=>l.worldId==world['id']).length} ${s.tr('مرحلة','stages')}'),
                      trailing:const Icon(Icons.chevron_right),
                      onTap:available.any((l)=>l.worldId==world['id'])
                        ?()=>update(()=>worldId='${world['id']}'):null),
                ]:[
                  for(final level in candidates)
                    ListTile(leading:const Icon(Icons.extension,color:PQColors.gold),
                      title:Text('${level.code} · ${localized(level.title,s.arabic)}'),
                      onTap:()=>Navigator.pop(sheet,level)),
                ])),
            ],
          )));
        });
      });
    if(!_current(epoch,bearer)||selected==null)return;
    final confirm=await showDialog<bool>(context:context,builder:(ctx)=>AlertDialog(
      title:Text(s.tr('إرسال تحدي مباشر؟','Send live challenge?')),
      content:Text('${friend['name']} · ${selected.code} · ${localized(selected.title,s.arabic)}'),
      actions:[
        TextButton(onPressed:()=>Navigator.pop(ctx,false),child:Text(s.tr('إلغاء','Cancel'))),
        FilledButton(onPressed:()=>Navigator.pop(ctx,true),child:Text(s.tr('إرسال','Send'))),
      ]));
    if(!_current(epoch,bearer)||confirm!=true)return;
    await _act(()=>s.api.post('social/challenges',{'friend_user_id':friendId,'mode':'live','level_id':selected.id}));
  }
  Future<void> _chooseGeneral(Map<String,dynamic> friend) async {
    if(_acting||s.offline)return;
    final bearer=s.api.token,epoch=_identityEpoch;
    final confirmed=await showDialog<bool>(context:context,builder:(ctx)=>AlertDialog(
      title:Text(s.tr('تحدي عام','General challenge')),
      content:Text(s.tr(
        'تحدي ${friend['name']} لمدة 48 ساعة بعد القبول. يُحسب أفضل مجموع نقاط للمراحل المكتملة على السيرفر أثناء التحدي، مرة واحدة لكل مرحلة، بدون مكافآت إضافية.',
        'Challenge ${friend['name']} for 48 hours after acceptance. Your best verified normal-game score per stage counts once, with no extra rewards.')),
      actions:[TextButton(onPressed:()=>Navigator.pop(ctx,false),child:Text(s.tr('إلغاء','Cancel'))),
        FilledButton(onPressed:()=>Navigator.pop(ctx,true),child:Text(s.tr('إرسال','Send')))]));
    if(!_current(epoch,bearer)||confirmed!=true)return;
    await _act(()=>s.api.post('social/challenges',{'friend_user_id':number(friend['player_id']),'mode':'general'}));
  }
  Widget _friend(Map<String,dynamic> f)=>Card(
    color:const Color(0xFF23123F),margin:const EdgeInsets.symmetric(vertical:4),
    child:ListTile(
      leading:_avatar(f),title:Text('${f['name']??''}'),
      subtitle:Row(mainAxisSize:MainAxisSize.min,children:[
        _tag(f['online']==true),const SizedBox(width:6),
        Text('#${f['friend_id']??''}',style:const TextStyle(fontSize:10)),
      ]),
      trailing:PopupMenuButton<String>(tooltip:s.tr('خيارات الصديق','Friend options'),
        onSelected:(action){
          final id=number(f['player_id']);
          if(action=='live'){
            unawaited(_chooseLiveStage(f));
          }else if(action=='general'){
            unawaited(_chooseGeneral(f));
          }else if(action=='remove')_act(()=>s.api.post('social/friends/$id/remove'));
          else if(action=='block')_act(()=>s.api.post('social/friends/$id/block'));
        },
        itemBuilder:(_)=>[
          PopupMenuItem(value:'live',child:Text(s.tr('⚔️ تحدي مباشر','⚔️ Live challenge'))),
          PopupMenuItem(value:'general',child:Text(s.tr('تحدي عام','General challenge'))),
          PopupMenuItem(value:'remove',child:Text(s.tr('إلغاء الصداقة','Remove friend'))),
          PopupMenuItem(value:'block',child:Text(s.tr('حظر','Block'))),
        ]),
    ));
  Widget _request(Map<String,dynamic> req) {
    final from=obj(req['from']);
    return Card(color:const Color(0xFF241443),child:ListTile(
      leading:_avatar(from),title:Text('${from['name']??''}'),
      subtitle:Text('#${from['friend_id']??''}'),
      trailing:Wrap(spacing:2,children:[
        IconButton(icon:const Icon(Icons.check_circle,color:Color(0xFF5EE88A)),
          tooltip:s.tr('قبول','Accept'),onPressed:_acting?null:
            ()=>_act(()=>s.api.post('social/requests/${req['id']}/accept'))),
        IconButton(icon:const Icon(Icons.cancel,color:Color(0xFFF58EA1)),
          tooltip:s.tr('رفض','Decline'),onPressed:_acting?null:
            ()=>_act(()=>s.api.post('social/requests/${req['id']}/decline'))),
      ]),
    ));
  }
  Widget _challenge(Map<String,dynamic> c){
    final participants=arr(c['participants']).map(obj).toList();
    final names=participants.map((p)=>'${obj(p['player'])['name']??'?'}').join(' VS ');
    final state='${c['state']??''}',id='${c['id']??''}';
    final me=number(s.player['id']);
    final opponent=number(c['opponent_id']);
    final pending=state=='pending';
    final accepted=state=='accepted';
    final scores=participants.map((p)=>'${obj(p['player'])['name']}: ${p['score']??'—'}').join(' | ');
    final general=c['mode']=='general';
    final label=general?s.tr('تحدي عام لمدة 48 ساعة','48-hour general challenge'):'${localized(c['world_title'],s.arabic)} · '
      '${s.tr('المرحلة','Stage')} ${number(c['level_number'])}';

    return Card(color:const Color(0xFF211340),margin:const EdgeInsets.only(bottom:8),
      child:Padding(padding:const EdgeInsets.all(10),child:Column(
        crossAxisAlignment:CrossAxisAlignment.stretch,children:[
        Row(children:[const Icon(Icons.sports_esports,color:PQColors.gold),
          const SizedBox(width:6),
          Expanded(child:Text(names,overflow:TextOverflow.ellipsis,
            style:const TextStyle(fontWeight:FontWeight.bold))),
          Text(c['mode']=='live'?s.tr('مباشر','LIVE'):general?s.tr('عام','GENERAL'):s.tr('غير متزامن','ASYNC'),style:const TextStyle(
            color:PQColors.gold,fontSize:11,fontWeight:FontWeight.bold))]),
        const SizedBox(height:4),
        Text('$label · ${switch(state){'pending'=>s.tr('قيد الانتظار','Pending'),'accepted'=>s.tr('نشط','Active'),'completed'=>s.tr('مكتمل','Completed'),'cancelled'=>s.tr('ملغى','Cancelled'),'declined'=>s.tr('مرفوض','Declined'),'expired'=>s.tr('منتهي','Expired'),_=>s.tr('غير متاح','Unavailable')}}',
          style:const TextStyle(fontSize:12)),
        if(accepted||state=='completed')Row(children:[
          for(final participant in participants)
            Expanded(child:Padding(padding:const EdgeInsets.all(3),
              child:Column(children:[
                Text('${obj(participant['player'])['name']??''}',
                  maxLines:1,overflow:TextOverflow.ellipsis,
                  style:TextStyle(color:number(obj(participant['player'])['player_id'])==me
                    ?const Color(0xFF5DFFC3):const Color(0xFFFF9AB5),fontSize:11)),
                Text(general?'${number(participant['score'])} pts':'${number(participant['pieces_placed'])} / ${number(participant['pieces_total'])}',
                  textDirection:TextDirection.ltr,style:TextStyle(
                    color:number(obj(participant['player'])['player_id'])==me
                      ?const Color(0xFF5DFFC3):const Color(0xFFFF9AB5),
                    fontWeight:FontWeight.bold)),
              ]))),
        ]),
        if(state=='completed')Text(scores,style:const TextStyle(color:PQColors.gold)),
        if(state=='completed'&&c['finish_reason']=='forfeit'||state=='completed'&&c['finish_reason']=='disconnect')
          Text(s.tr('انتهى التحدي بسبب انسحاب أو انقطاع الاتصال','Challenge decided by forfeit or disconnect'),
            style:const TextStyle(fontSize:11,color:PQColors.gold)),
        if(state=='completed')Text(
          c['winner_id']==null?s.tr('تعادل','Draw'):
          number(c['winner_id'])==me?s.tr('🏆 فزت!','🏆 You won!'):
          s.tr('فاز المنافس','Opponent won')),
        const SizedBox(height:5),
        Wrap(spacing:8,children:[
          if(pending&&me==opponent)TextButton.icon(
            onPressed:_acting?null:()=>_act(()=>s.api.post('social/challenges/$id/accept')),
            icon:const Icon(Icons.check),label:Text(s.tr('اقبل التحدي','Accept'))),
          if(pending&&me==opponent)TextButton(
            onPressed:_acting?null:()=>_act(()=>s.api.post('social/challenges/$id/decline')),
            child:Text(s.tr('رفض','Decline'))),
          if(pending&&me==number(c['creator_id']))TextButton(
            onPressed:_acting?null:()=>_act(()=>s.api.post('social/challenges/$id/cancel')),
            child:Text(s.tr('إلغاء','Cancel'))),
          if(accepted&&general)Text(s.tr('العب المراحل العادية؛ تُحسب نقاطك تلقائيًا حتى انتهاء التحدي.','Play normal stages; scores update automatically until the deadline.')),
          if(accepted&&c['mode']=='async')FilledButton.icon(
            onPressed:_acting?null:()=>widget.onPlay(id,'${c['level_id']}','${c['mode']}'),
            icon:const Icon(Icons.play_arrow),
            label:Text(s.tr('العب التحدي','Play challenge'))),
          if(accepted&&c['mode']=='live')FilledButton.icon(
            onPressed:_acting||s.offline||s.activeGameplayChallenge!=null?null:()=>widget.onPlay(id,'${c['level_id']}','live'),
            icon:const Icon(Icons.play_arrow),label:Text(s.tr('فتح / استعادة الحلبة','Open / resume arena'))),
          if(state=='completed')TextButton.icon(
            onPressed:_acting?null:()=>_act(()=>s.api.get('social/challenges/$id')),
            icon:const Icon(Icons.refresh),label:Text(s.tr('تحديث','Refresh'))),
        ]),
      ])));
  }
  @override Widget build(BuildContext context) {
    if(_loading&&_me.isEmpty)return const Center(child:CircularProgressIndicator(color:PQColors.gold));
    if(_error!=null&&_me.isEmpty)return Center(child:Column(mainAxisSize:MainAxisSize.min,children:[
      Padding(padding:const EdgeInsets.all(18),child:Text(_error!,textAlign:TextAlign.center)),
      FilledButton(onPressed:()=>_reload(),child:Text(s.tr('إعادة المحاولة','Retry')))]));
    final friends=arr(_friends['friends']).map(obj).toList();
    final requests=arr(_friends['requests']).map(obj).toList();
    final challenges=arr(_challenges['challenges']).map(obj).toList();
    final friendId='${_me['friend_id']??''}';
    return RefreshIndicator(onRefresh:_reload,child:ListView(
      padding:const EdgeInsets.all(12),children:[
        _panel(s.tr('👥 ساحة الأصدقاء','👥 Friends Arena'),Column(
          crossAxisAlignment:CrossAxisAlignment.stretch,children:[
          Text(s.tr('رقم صديقك الثابت','Your permanent Friend ID')),
          SelectableText(friendId,style:const TextStyle(
            fontSize:24,color:PQColors.gold,fontWeight:FontWeight.w900)),
          Wrap(spacing:7,children:[
            TextButton.icon(onPressed:()=>Clipboard.setData(ClipboardData(text:friendId)),
              icon:const Icon(Icons.copy),label:Text(s.tr('نسخ ID','Copy ID'))),
            TextButton.icon(onPressed:()async{
              await SharePlus.instance.share(ShareParams(text:
                'PuzzleQuest Friends Arena ⚔️\n${_me['share_url']??''}\nFriend ID: $friendId'));
            },icon:const Icon(Icons.share),label:Text(s.tr('مشاركة الرابط','Share link'))),
          ]),
          SwitchListTile(contentPadding:EdgeInsets.zero,
            title:Text(s.tr('الظهور أوفلاين','Appear offline')),
            value:_me['invisible']==true,onChanged:_acting?null:(value)=>_act(()async{
              final bearer=s.api.token,epoch=_identityEpoch;
              final result=await s.api.post('social/presence',{'invisible':value});
              if(_current(epoch,bearer))setState(()=>_me={..._me,'invisible':value});return result;
            })),
          const SizedBox(height:8),
          TextField(controller:_id,keyboardType:TextInputType.number,
            maxLength:10,decoration:InputDecoration(
              labelText:s.tr('أدخل Friend ID (10 أرقام)','Enter 10-digit Friend ID'),
              prefixIcon:const Icon(Icons.person_add_alt_1))),
          FilledButton.icon(onPressed:_acting?null:()=>_act(()=>
            s.api.post('social/requests',{'friend_id':_id.text.trim()})),
            icon:const Icon(Icons.person_add),
            label:Text(s.tr('إرسال طلب صداقة','Send friend request'))),
        ])),
        if(requests.isNotEmpty)_panel(s.tr('طلبات الصداقة','Friend requests'),
          Column(children:requests.map(_request).toList())),
        _panel(s.tr('الأصدقاء (${friends.length})','Friends (${friends.length})'),
          friends.isEmpty?Text(s.tr('لم تضف أصدقاء بعد. شارك رقمك أو رابطك.',
            'No friends yet. Share your ID or link.')):
          Column(children:friends.map(_friend).toList())),
        _panel(s.tr('⚔️ التحديات (${challenges.length})',
              '⚔️ Challenges (${challenges.length})'),
          challenges.isEmpty?Text(s.tr('لا توجد تحديات بعد.',
            'No challenges yet.')):
          Column(children:challenges.map(_challenge).toList())),
      ]));
  }
}
