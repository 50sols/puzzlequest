import 'dart:async';
import 'package:flutter/material.dart';
import '../core/models.dart';
import '../core/session.dart';
import '../core/theme.dart';
import '../widgets/verified_level_image.dart';

/// Wallet art uses the approved purple/gold PuzzleQuest palette.
class PlayerWalletIcon extends StatelessWidget {
  const PlayerWalletIcon({super.key,this.size=40});
  final double size;
  @override
  Widget build(BuildContext context)=>Semantics(
    label:'Wallet',image:true,
    child:Container(width:size,height:size,
      decoration:BoxDecoration(
        gradient:const LinearGradient(colors:[PQColors.primary,PQColors.surface]),
        borderRadius:BorderRadius.circular(size*.26),
        border:Border.all(color:PQColors.gold,width:1.5),
        boxShadow:[BoxShadow(color:PQColors.gold.withValues(alpha:.18),
          blurRadius:8)],
      ),child:Icon(Icons.account_balance_wallet_rounded,
        color:PQColors.gold,size:size*.63)),
  );
}

/// Read-only inventory. No balance or reward can be minted on the device.
class PlayerWalletScreen extends StatefulWidget {
  const PlayerWalletScreen({super.key,required this.session,this.onOpenPicture});
  final PuzzleSession session;
  final Future<void> Function(LevelSpec)? onOpenPicture;
  @override
  State<PlayerWalletScreen> createState()=>_PlayerWalletScreenState();
}
class _PlayerWalletScreenState extends State<PlayerWalletScreen> {
  late Future<Map<String,dynamic>> _future;
  final List<Map<String,dynamic>> _older=[];
  int? _nextPage;
  int _walletTab=0;
  bool _moreBusy=false,_liveBusy=false;
  String? _moreError,_bearer;
  bool _revoked=false;
  int _epoch=0;
  bool _current(int epoch,String? bearer)=>mounted&&epoch==_epoch&&s.api.token==bearer&&!s.reauthenticationRequired;
  void _identityChanged(){
    if(_bearer==s.api.token&&_revoked==s.reauthenticationRequired)return;
    _bearer=s.api.token;_revoked=s.reauthenticationRequired;_epoch++;
    if(!mounted)return;
    setState((){_older.clear();_nextPage=null;_moreError=null;_walletTab=0;_future=_read();});
  }
  PuzzleSession get s=>widget.session;

  @override
  void initState(){
    super.initState();
    _bearer=s.api.token;_revoked=s.reauthenticationRequired;
    _future=_read();s.addListener(_identityChanged);
    s.scheduler.register(this,'wallet',seconds:()=>s.visibleRefreshSeconds,
      enabled:()=>mounted&&s.foreground&&s.authenticated&&!s.offline&&!s.reauthenticationRequired&&(ModalRoute.of(context)?.isCurrent??true),run:_silentRefresh);
  }
  @override void dispose(){s.removeListener(_identityChanged);s.scheduler.remove(this);super.dispose();}
  Future<void> _silentRefresh() async {
    if(!mounted||_liveBusy||_moreBusy||!s.foreground||!s.authenticated||s.offline||
       !(ModalRoute.of(context)?.isCurrent??true))return;
    _liveBusy=true;
    final epoch=_epoch,bearer=s.api.token;
    try{
      final data=await _read(background:true);
      if(_current(epoch,bearer)&&s.foreground&&(ModalRoute.of(context)?.isCurrent??true)){
        setState(()=>_future=Future.value(data));await s.refreshVisibleSession();
      }
    }catch(_){/* Keep last verified wallet data on transport failure. */}
    finally{_liveBusy=false;}
  }
  Future<Map<String,dynamic>> _read({bool background=false}) async {
    if(!s.authenticated||s.offline||s.reauthenticationRequired)return {};
    return s.api.get('wallet/overview',background:background);
  }
  Future<void> _refresh() async {
    if(!mounted)return;
    setState((){
      _older.clear();
      _nextPage=null;
      _moreError=null;
      _future=_read();
    });
    try{await s.refreshPlayer();}catch(_){}
    try{await _future;}catch(_){}
  }
  Future<void> _more() async {
    final page=_nextPage;
    if(page==null||_moreBusy||s.offline||s.reauthenticationRequired||!s.authenticated)return;
    final epoch=_epoch,bearer=s.api.token;
    setState((){_moreBusy=true;_moreError=null;});
    try{
      final data=await s.api.get('wallet/overview?page='+page.toString());
      if(!_current(epoch,bearer))return;
      setState((){
        final seen=_older.map((e)=>e['id']).toSet();
        for(final raw in arr(data['activity'])){
          final row=obj(raw);
          if(seen.add(row['id']))_older.add(row);
        }
        final next=number(data['next_page']);
        _nextPage=next>0?next:null;
      });
    }catch(_){
      if(_current(epoch,bearer))setState(()=>_moreError=s.tr('فشل تحميل الحركات الأقدم، حاول مرة أخرى.',
        'Could not load older transactions. Please retry.'));
    }finally{
      if(mounted)setState(()=>_moreBusy=false);
    }
  }
  Widget _panel(Widget child)=>Container(
    padding:const EdgeInsets.all(14),
    decoration:BoxDecoration(color:PQColors.surface,
      border:Border.all(color:PQColors.gold.withValues(alpha:.27)),
      borderRadius:BorderRadius.circular(20)),
    child:child);
  Widget _title(String text)=>Padding(
    padding:const EdgeInsets.only(top:20,bottom:10),
    child:Text(text,style:const TextStyle(color:PQColors.gold,
      fontSize:18,fontWeight:FontWeight.bold)));
  Widget _balance(IconData icon,String title,int value)=>_panel(
    Row(children:[
      Icon(icon,color:PQColors.gold,size:28),
      const SizedBox(width:9),
      Expanded(child:Column(crossAxisAlignment:CrossAxisAlignment.start,
        children:[
          Text(title,style:const TextStyle(color:PQColors.muted,fontSize:12)),
          Text(value.toString(),style:const TextStyle(
            fontWeight:FontWeight.bold,fontSize:21)),
        ])),
    ]));
  Widget _stat(String title,int value)=>_panel(Column(children:[
    Text(value.toString(),style:const TextStyle(
      color:PQColors.gold,fontSize:22,fontWeight:FontWeight.bold)),
    Text(title,textAlign:TextAlign.center,
      style:const TextStyle(fontSize:11)),
  ]));
  String _sourceTitle(String value){
    if(value.startsWith('ad:'))return s.tr('مكافأة إعلان مؤكدة','Verified ad reward');
    if(value.startsWith('first:'))return s.tr('إكمال مرحلة لأول مرة','First completion');
    if(value.startsWith('daily:'))return s.tr('مكافأة يومية','Daily reward');
    if(value.startsWith('mission:'))return s.tr('مكافأة مهمة','Mission reward');
    if(value.startsWith('purchase:'))return s.tr('شراء من المتجر','Shop purchase');
    if(value.startsWith('chest:'))return s.tr('صندوق المكافأة','Reward chest');
    if(value.startsWith('hint:'))return s.tr('استخدام تلميح','Hint spent');
    if(value.startsWith('preview:'))return s.tr('معاينة الصورة','Image preview');
    if(value.startsWith('shuffle:'))return s.tr('خلط القطع','Puzzle shuffle');
    if(value.startsWith('building:'))return s.tr('ترقية القرية','Village upgrade');
    if(value=='initial')return s.tr('هدية البداية','Starting gift');
    return s.tr('حركة محفظة','Wallet activity');
  }
  Widget _picture(Map<String,dynamic> progress){
    final id=(progress['level_id']??'').toString();
    final matching=s.levels.where((level)=>level.id==id);
    final level=matching.isEmpty?null:matching.first;
    return Padding(padding:const EdgeInsets.only(bottom:8),
      child:_panel(Row(children:[
        ClipRRect(borderRadius:BorderRadius.circular(12),
          child:level==null
            ?const SizedBox(width:62,height:62,
                child:Icon(Icons.collections_rounded,color:PQColors.gold,size:34))
            :VerifiedLevelImage(level:level,width:62,height:62)),
        const SizedBox(width:11),
        Expanded(child:Column(crossAxisAlignment:CrossAxisAlignment.start,
          children:[
            Text(level==null?id:localized(level.title,s.arabic),
              maxLines:2,overflow:TextOverflow.ellipsis,
              style:const TextStyle(fontWeight:FontWeight.bold)),
            Text(level?.code??id,
              style:const TextStyle(fontSize:11,color:PQColors.muted)),
          ])),
        Text('★ ${number(progress['best_stars'])}',
          style:const TextStyle(fontSize:17,color:PQColors.gold)),
        if(level!=null&&widget.onOpenPicture!=null&&number(progress['best_stars'])>0)
          IconButton(key:ValueKey('wallet-wallpaper-$id'),
            tooltip:s.tr('استخدام الصورة كخلفية','Use picture as wallpaper'),
            icon:const Icon(Icons.wallpaper,color:PQColors.gold),
            onPressed:()=>unawaited(widget.onOpenPicture!(level))),
      ])));
  }
  Widget _transaction(Map<String,dynamic> entry){
    final delta=obj(entry['delta']);
    final changes=<String>[];
    for(final resource in ['coins','hints','shuffle_uses','full_image_uses']){
      final n=number(delta[resource]);
      if(n==0)continue;
      final label=switch(resource){
        'coins'=>s.tr('عملة','coins'),
        'hints'=>s.tr('تلميح','hints'),
        'shuffle_uses'=>s.tr('خلط','shuffles'),
        _=>s.tr('صورة','previews'),
      };
      changes.add((n>0?'+':'')+n.toString()+' '+label);
    }
    return Padding(padding:const EdgeInsets.only(bottom:8),
      child:_panel(Row(children:[
        Icon(changes.any((e)=>e.startsWith('-'))
          ?Icons.outbox_rounded:Icons.card_giftcard_rounded,
          color:PQColors.gold),
        const SizedBox(width:9),
        Expanded(child:Column(crossAxisAlignment:CrossAxisAlignment.start,
          children:[
            Text(_sourceTitle((entry['reference']??'').toString()),
              style:const TextStyle(fontWeight:FontWeight.bold)),
            Text((entry['created_at']??'').toString(),
              style:const TextStyle(fontSize:10,color:PQColors.muted)),
          ])),
        Flexible(child:Text(changes.join(' | '),textAlign:TextAlign.end,
          style:const TextStyle(color:PQColors.gold,fontSize:11))),
      ])));
  }

  @override
  Widget build(BuildContext context)=>FutureBuilder<Map<String,dynamic>>(
    key:ValueKey(_epoch),future:_future,builder:(context,snapshot){
      final data=snapshot.data??<String,dynamic>{};
      final ready=snapshot.hasData;
      final wallet=data['wallet'] is Map
        ?obj(data['wallet']):s.reauthenticationRequired?<String,dynamic>{}:obj(s.player['wallet']);
      final counts=obj(data['claim_counts']);
      final badges=arr(data['achievements']).map((v)=>v.toString()).toList();
      final pictures=arr(data['pictures']).map(obj).toList();
      final history=[
        ...arr(data['activity']).map(obj),
        ..._older,
      ];
      // Initialize pagination from the first response without requesting
      // anything on a failed/offline route.
      if(ready&&_nextPage==null&&_older.isEmpty){
        final next=number(data['next_page']);
        _nextPage=next>0?next:null;
      }
      return RefreshIndicator(onRefresh:_refresh,child:ListView(
        padding:const EdgeInsets.fromLTRB(14,8,14,30),
        children:[
          _panel(Row(children:[
            const PlayerWalletIcon(size:58),
            const SizedBox(width:12),
            Expanded(child:Column(crossAxisAlignment:CrossAxisAlignment.start,
              children:[
                Text(s.tr('محفظة اللاعب','Player Wallet'),
                  style:const TextStyle(fontSize:19,fontWeight:FontWeight.bold)),
                Text(s.displayName,style:const TextStyle(color:PQColors.muted)),
                Text(s.tr('الرصيد والمقتنيات والمكافآت الموثقة',
                  'Balances, collectibles and verified rewards'),
                  style:const TextStyle(fontSize:11,color:PQColors.muted)),
              ])),
            IconButton(tooltip:s.tr('تحديث','Refresh'),
              icon:const Icon(Icons.refresh,color:PQColors.gold),
              onPressed:_refresh),
          ])),
          if(!ready&&!snapshot.hasError&&!s.offline)
            const LinearProgressIndicator(color:PQColors.gold),
          if(snapshot.hasError||s.offline)Padding(
            padding:const EdgeInsets.only(top:8),
            child:Text(s.tr(
              'يعرض آخر رصيد محفوظ. سجل المحفظة والشارات يتطلب الاتصال وتحديث السيرفر.',
              'Showing last saved balance. History and badges need the updated server.'),
              style:const TextStyle(color:PQColors.muted))),
          SingleChildScrollView(
            scrollDirection:Axis.horizontal,
            padding:const EdgeInsets.only(top:12,bottom:8),
            child:Row(children:[
              for(final tab in [
                (0,s.tr('الأرصدة','Balances')),
                (1,s.tr('المقتنيات','Collection')),
                (2,s.tr('المكافآت','Rewards')),
                (3,s.tr('السجل','History')),
              ])Padding(padding:const EdgeInsetsDirectional.only(end:7),
                child:ChoiceChip(
                  label:Text(tab.$2),selected:_walletTab==tab.$1,
                  onSelected:(_)=>setState(()=>_walletTab=tab.$1))),
            ]),
          ),
          if(_walletTab==0)...[
            _title(s.tr('الأرصدة والأدوات','Balances & tools')),
            LayoutBuilder(builder:(context,box){
              final w=(box.maxWidth-10)/2;
              return Wrap(spacing:10,runSpacing:10,children:[
                SizedBox(width:w,child:_balance(Icons.monetization_on_rounded,
                  s.tr('العملات الحالية','Current coins'),number(wallet['coins']))),
                SizedBox(width:w,child:_balance(Icons.lightbulb_rounded,
                  s.tr('التلميحات','Hints'),number(wallet['hints']))),
                SizedBox(width:w,child:_balance(Icons.shuffle_rounded,
                  s.tr('خلط القطع','Shuffles'),number(wallet['shuffle_uses']))),
                SizedBox(width:w,child:_balance(Icons.image_rounded,
                  s.tr('معاينة الصورة','Image previews'),number(wallet['full_image_uses']))),
              ]);
            }),
            const SizedBox(height:10),
            Row(children:[
              Expanded(child:_stat(s.tr('إجمالي العملات التي جمعتها',
                'Lifetime earned coins'),number(data['lifetime_coins']))),
              const SizedBox(width:8),
              Expanded(child:_stat(s.tr('إعلانات مكافأة تم التحقق منها',
                'Verified rewarded ads'),number(data['rewarded_ads_watched']))),
            ]),
            const SizedBox(height:9),
            _panel(Text(s.tr(
              'ترتيبك يعتمد على العملات المكتسبة طوال اللعب، وليس رصيد العملات الحالي.',
              'Rankings use all-time earned coins, not your spendable balance.'))),
          ],
          if(ready&&!s.offline&&s.authenticated)...[
            if(_walletTab==1)...[
              _title(s.tr('مقتنياتي وإنجازاتي','My collection & achievements')),
              if(badges.contains('crown_10000_coins'))
                Padding(padding:const EdgeInsets.only(bottom:8),
                  child:_panel(Row(children:[
                    const Text('👑',style:TextStyle(fontSize:35)),
                    const SizedBox(width:12),
                    Expanded(child:Column(crossAxisAlignment:CrossAxisAlignment.start,
                      children:[
                        Text(s.tr('تاج جامع العملات','Coin Collector Crown'),
                          style:const TextStyle(fontWeight:FontWeight.bold)),
                        Text(s.tr('مقتنى دائم عند جمع ١٠٬٠٠٠ عملة مكتسبة',
                          'Permanent collectible for earning 10,000 coins'),
                          style:const TextStyle(color:PQColors.muted,fontSize:12)),
                      ])),
                    const Icon(Icons.verified_rounded,color:Color(0xFF61DB78)),
                  ]))),
              Row(children:[
                Expanded(child:_stat(s.tr('الصور','Pictures'),
                  number(data['pictures_collected']))),
                const SizedBox(width:8),
                Expanded(child:_stat(s.tr('النجوم','Stars'),
                  number(data['best_stars']))),
              ]),
              _title(s.tr('الصور التي جمعتها','Collected pictures')),
              if(pictures.isNotEmpty&&widget.onOpenPicture!=null)
                Padding(padding:const EdgeInsets.only(bottom:8),child:_panel(Text(s.tr(
                  'صورك المكتسبة ملكك! اضغط أيقونة الخلفية بجانب الصورة لمعاينتها، ثم اختر الشاشة الرئيسية أو شاشة القفل أو كليهما، أو شارك الصورة.',
                  'Your earned pictures are yours! Tap the wallpaper icon to preview a picture, then choose Home, Lock screen or both, or share it.')))),
              if(pictures.isEmpty)_panel(Text(s.tr(
                'لم تجمع صورًا حتى الآن.','No pictures collected yet.'))),
              for(final progress in pictures)_picture(progress),
              _title(s.tr('الشارات المكتسبة','Earned badges')),
              if(badges.isEmpty)_panel(Text(s.tr(
                'لم تحصل على شارات حتى الآن.','No earned badges yet.')))
              else Wrap(spacing:8,runSpacing:8,children:[
                for(final badge in badges)Chip(
                  avatar:badge=='crown_10000_coins'
                    ?const Text('👑',style:TextStyle(fontSize:18))
                    :const Icon(Icons.workspace_premium_rounded,
                      color:PQColors.gold,size:18),
                  label:Text(badge=='crown_10000_coins'
                    ?s.tr('تاج ١٠٬٠٠٠ عملة','10,000 Coin Crown')
                    :badge.replaceAll('_',' ')),
                  side:const BorderSide(color:PQColors.gold),
                  backgroundColor:PQColors.surface),
              ]),
            ],
            if(_walletTab==2)...[
              _title(s.tr('المكافآت والتحصيل','Rewards & claims')),
              Row(children:[
                Expanded(child:_stat(s.tr('المكافآت اليومية','Daily claims'),
                  number(counts['daily']))),
                const SizedBox(width:8),
                Expanded(child:_stat(s.tr('المهام','Missions'),
                  number(counts['mission']))),
                const SizedBox(width:8),
                Expanded(child:_stat(s.tr('الصناديق','Chests'),
                  number(counts['chest']))),
              ]),
              const SizedBox(height:8),
              Row(children:[
                Expanded(child:_stat(s.tr('إعلانات المكافأة المؤكدة',
                  'Verified rewarded ads'),number(data['rewarded_ads_watched']))),
                const SizedBox(width:8),
                Expanded(child:_stat(s.tr('العملات المكتسبة',
                  'Coins earned'),number(data['lifetime_coins']))),
              ]),
              _title(s.tr('حركات المكافآت','Reward transactions')),
              for(final entry in history.where((e){
                final reference='${e['reference']??''}';
                return ['ad:','first:','daily:','mission:','chest:']
                    .any((prefix)=>reference.startsWith(prefix));
              }))_transaction(entry),
              if(_nextPage!=null)OutlinedButton.icon(
                onPressed:_moreBusy?null:_more,
                icon:const Icon(Icons.expand_more),
                label:Text(s.tr('المزيد من المكافآت','Load more rewards'))),
            ],
            if(_walletTab==3)...[
              _title(s.tr('سجل المكافآت والاستخدام','Rewards & spending history')),
              if(history.isEmpty)_panel(Text(s.tr(
                'لا توجد حركات مسجلة بعد.','No activity recorded yet.'))),
              for(final row in history)_transaction(row),
              if(_moreError!=null)Text(_moreError!,
                style:const TextStyle(color:PQColors.danger)),
              if(_nextPage!=null)OutlinedButton.icon(
                onPressed:_moreBusy?null:_more,
                icon:_moreBusy
                  ?const SizedBox(width:18,height:18,
                      child:CircularProgressIndicator(strokeWidth:2))
                  :const Icon(Icons.expand_more),
                label:Text(s.tr('عرض حركات أقدم','Load older activity'))),
            ],
          ],
        ],
      ));
    });
}
