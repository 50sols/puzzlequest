import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import '../core/session.dart';
import '../core/theme.dart';

/// Invite-only, ad-free QA chest. No ad counters, real-money balances, or
/// payment promises are exposed by the game: the code proves gameplay QA only.
class TesterQuestCard extends StatefulWidget {
  const TesterQuestCard({super.key,required this.session});
  final PuzzleSession session;
  @override
  State<TesterQuestCard> createState()=>_TesterQuestCardState();
}
class _TesterQuestCardState extends State<TesterQuestCard> {
  late Future<Map<String,dynamic>> _status;
  final _feedback=TextEditingController();
  bool _busy=false;
  String? _error;
  PuzzleSession get s=>widget.session;

  @override
  void initState(){
    super.initState();
    _reload();
  }
  void _reload(){
    // Do not start network requests for offline or unauthenticated routes.
    // This also prevents widget-test HTTP 400 exceptions from detached routes.
    _status=(!s.authenticated || s.offline)
        ?Future<Map<String,dynamic>>.value({'enrolled':false})
        :s.api.get('testing/status');
  }
  Future<void> _submitFeedback() async {
    if(_busy)return;
    setState((){_busy=true;_error=null;});
    try {
      await s.api.post('testing/feedback',{'feedback':_feedback.text.trim()});
      if(mounted)setState(_reload);
    }catch(_){
      if(mounted)setState(()=>_error=s.tr(
        'اكتب ملاحظات حقيقية لا تقل عن 20 حرفًا.',
        'Please provide at least 20 characters of genuine QA feedback.'));
    }finally{if(mounted)setState(()=>_busy=false);}
  }
  Future<void> _claim() async {
    if(_busy)return;
    setState((){_busy=true;_error=null;});
    try{
      await s.api.post('testing/chest/claim');
      if(mounted)setState(_reload);
    }catch(_){
      if(mounted)setState(()=>_error=s.tr(
        'لم تكتمل شروط هذا الأسبوع بعد. حاول بعد إكمال أيام اللعب.',
        'This QA week is not complete yet.'));
    }finally{if(mounted)setState(()=>_busy=false);}
  }

  @override void dispose(){_feedback.dispose();super.dispose();}

  @override Widget build(BuildContext context){
    if(!s.authenticated||s.offline)return const SizedBox.shrink();
    return FutureBuilder<Map<String,dynamic>>(
      future:_status,
      builder:(context,snapshot){
        if(!snapshot.hasData||snapshot.data?['enrolled']!=true)
          return const SizedBox.shrink();
        final data=snapshot.data!;
        final days=data['days'] is List?data['days'] as List:const [];
        final chest=data['chest'] is Map
            ?Map<String,dynamic>.from(data['chest'] as Map):null;
        final complete=(data['completed_days'] as num?)?.toInt()??0;
        final code=chest?['code']?.toString()??'';
        return Container(
          margin:const EdgeInsets.symmetric(vertical:14),
          padding:const EdgeInsets.all(16),
          decoration:BoxDecoration(
            gradient:LinearGradient(colors:[
              PQColors.primary,PQColors.surface]),
            border:Border.all(color:PQColors.gold,width:1.6),
            borderRadius:BorderRadius.circular(20)),
          child:Column(crossAxisAlignment:CrossAxisAlignment.start,children:[
            Row(children:[
              const Icon(Icons.inventory_2_rounded,color:PQColors.gold,size:32),
              const SizedBox(width:10),
              Expanded(child:Text(s.tr('صندوق مختبر اللعبة','Tester Chest'),
                style:const TextStyle(fontSize:20,fontWeight:FontWeight.bold))),
            ]),
            const SizedBox(height:8),
            Text(s.tr(
              'برنامج اختبار خاص: 15 دقيقة لعب فعلي كل يوم + تقرير أسبوعي. لا تحتاج مشاهدة أي إعلانات.',
              'Private QA study: 15 minutes of active play daily plus weekly feedback. No ads are required.'),
              style:const TextStyle(fontSize:12)),
            const SizedBox(height:12),
            Text(s.tr('الأيام المكتملة: $complete من 7',
              'Completed days: $complete of 7')),
            const SizedBox(height:6),
            Wrap(spacing:5,runSpacing:5,children:days.map((raw){
              final d=raw is Map?Map<String,dynamic>.from(raw)
                  :<String,dynamic>{};
              final done=d['complete']==true;
              final secs=(d['active_seconds'] as num?)?.toInt()??0;
              final label=(d['date']??'').toString();
              return Chip(
                avatar:Icon(done?Icons.check_circle:Icons.timer_outlined,
                  size:17,color:done?Colors.greenAccent:PQColors.gold),
                label:Text('${label.length>=10?label.substring(5):label} · ${secs~/60}/15',
                  style:const TextStyle(fontSize:11)),
                visualDensity:VisualDensity.compact,
              );
            }).toList()),
            const SizedBox(height:10),
            if(code.isNotEmpty) ...[
              const Center(child:Icon(Icons.workspace_premium_rounded,
                size:74,color:PQColors.gold)),
              Center(child:Text(s.tr('مبروك! الصندوق جاهز','Congratulations! Tester Chest unlocked'),
                style:const TextStyle(fontSize:18,fontWeight:FontWeight.bold))),
              const SizedBox(height:6),
              Center(child:SelectableText(code,
                style:const TextStyle(color:PQColors.gold,fontSize:19,
                  letterSpacing:1,fontWeight:FontWeight.bold))),
              Center(child:TextButton.icon(
                onPressed:()=>Clipboard.setData(ClipboardData(text:code)),
                icon:const Icon(Icons.copy),label:Text(s.tr('نسخ الكود','Copy code')))),
              Text(s.tr('صوّر هذا الصندوق وأرسل الصورة في رسالة خاصة لمنظّم الاختبار.',
                'Take a screenshot of this chest and send it privately to the QA organizer.'),
                textAlign:TextAlign.center),
            ] else ...[
              TextField(
                controller:_feedback,
                maxLines:3,minLines:2,maxLength:2000,
                decoration:InputDecoration(
                  labelText:s.tr('ملاحظات الاختبار الأسبوعية','Weekly testing feedback'),
                  hintText:s.tr('اكتب المشاكل أو مقترحات التحسين...',
                    'Describe a bug, issue, or improvement...')),
              ),
              if(_error!=null)Text(_error!,
                style:const TextStyle(color:Colors.orangeAccent)),
              Row(children:[
                Expanded(child:OutlinedButton(
                  onPressed:_busy?null:_submitFeedback,
                  child:Text(s.tr('إرسال الملاحظات','Send feedback')))),
                const SizedBox(width:8),
                Expanded(child:FilledButton(
                  onPressed:_busy||data['ready_to_claim']!=true?null:_claim,
                  child:Text(s.tr('فتح الصندوق','Open Chest')))),
              ]),
              if(data['feedback_received']==true)
                Text(s.tr('تم تسجيل الملاحظات.','Feedback received.'),
                  style:const TextStyle(color:Colors.greenAccent)),
            ],
          ]),
        );
      },
    );
  }
}
