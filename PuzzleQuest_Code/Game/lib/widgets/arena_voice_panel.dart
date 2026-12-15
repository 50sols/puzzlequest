import 'dart:async';
import 'package:flutter/material.dart';
import 'package:flutter/foundation.dart' show defaultTargetPlatform,TargetPlatform,kIsWeb;
import 'package:flutter_webrtc/flutter_webrtc.dart';
import '../core/api.dart';
import '../core/models.dart';
import '../core/session.dart';
import '../core/theme.dart';

/// A generation race is recoverable: the next room snapshot supplies the
/// current generation. Actual loss of consent/authorization must close audio.
bool isTerminalVoiceError(ApiException error) {
  if(const {401,403,404,410}.contains(error.status))return true;
  if(error.status!=409)return false;
  return !const {'voice_peer_not_ready','voice_signal_already_sent'}.contains(error.message);
}

/// Local audio must not survive an extended loss of authenticated room state.
bool voiceConsentExpired(int elapsedMs,int lastVerifiedMs)=>elapsedMs-lastVerifiedMs>=25000;

/// Optional, private two-player audio. Microphone access is requested only by
/// the Join tap, starts muted, and is released on background/exit.
class ArenaVoicePanel extends StatefulWidget {
  const ArenaVoicePanel({super.key,required this.session,required this.challengeId});
  final PuzzleSession session;
  final String challengeId;
  @override State<ArenaVoicePanel> createState()=>_ArenaVoicePanelState();
}

class _ArenaVoicePanelState extends State<ArenaVoicePanel> with WidgetsBindingObserver {
  MediaStream? _local;
  RTCPeerConnection? _pc;
  Timer? _timer;
  final List<RTCIceCandidate> _pendingIce=[];
  String? _offerSdp,_answerSdp;
  int? _remoteDescriptionSignal;
  bool _offerSent=false;
  bool _joined=false,_muted=true,_peerJoined=false,_peerMuted=true;
  bool _busy=false,_polling=false,_connected=false,_remoteDescription=false;
  bool _closing=false,_failed=false;
  int _generation=-1,_cursor=0,_epoch=0,_muteRevision=0;
  final Stopwatch _consentClock=Stopwatch()..start();
  int _lastRoomVerified=0;
  void _onSessionChanged(){
    if(_voiceBearer!=null&&(s.api.token!=_voiceBearer||s.reauthenticationRequired)){
      unawaited(_leave(inform:false));
    }
  }
  void _tickVoice(){
    if(!_joined||_closing)return;
    if(voiceConsentExpired(_consentClock.elapsedMilliseconds,_lastRoomVerified)){
      _failed=true;_failureReason='signaling';unawaited(_leave());return;
    }
    unawaited(_poll());
  }
  String? _voiceBearer;
  String? _failureReason;
  bool _stillCurrent(int epoch,String? bearer)=>mounted&&epoch==_epoch&&
      bearer!=null&&s.api.token==bearer&&!_closing;
  int _reconnects=0;
  DateTime? _connectingSince;
  DateTime? _lastRestart;
  final List<Map<String,dynamic>> _outgoingIce=[];
  bool _sendingIce=false;
  PuzzleSession get s=>widget.session;
  String get _endpoint=>'social/challenges/${widget.challengeId}/voice';
  @override void initState(){
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    s.addListener(_onSessionChanged);
  }
  Future<void> _closePeer() async {
    final pc=_pc;_pc=null;
    _pendingIce.clear();_outgoingIce.clear();_remoteDescription=false;
    _offerSdp=null;_answerSdp=null;_offerSent=false;_remoteDescriptionSignal=null;
    _connected=false;
    if(pc!=null){
      pc.onIceCandidate=null;pc.onConnectionState=null;
      try{await pc.close();}catch(_){}
      try{await pc.dispose();}catch(_){}
    }
  }
  Future<void> _leave({bool inform=true,bool repaint=true}) async {
    if(_closing)return;
    _closing=true;
    _epoch++;_muteRevision++;
    final wasJoined=_joined;
    final bearer=_voiceBearer;
    _voiceBearer=null;
    _joined=false;_muted=true;_peerJoined=false;_peerMuted=true;
    s.releaseVoiceAudio(this);
    _timer?.cancel();_timer=null;
    final stream=_local;_local=null;
    // Release the actual microphone immediately, even when the API is down.
    if(stream!=null){
      final tracks=stream.getTracks();
      for(final track in tracks){try{track.enabled=false;}catch(_){}}
      for(final track in tracks){try{await track.stop();}catch(_){}}
      try{await stream.dispose();}catch(_){}
    }
    await _closePeer();
    try{await Helper.setSpeakerphoneOn(false);}catch(_){}
    if(!kIsWeb&&defaultTargetPlatform==TargetPlatform.android){
      try{await Helper.clearAndroidCommunicationDevice();}catch(_){}
    }
    _generation=-1;_cursor=0;
    if(inform&&wasJoined&&bearer!=null&&s.api.token==bearer){
      try{await s.api.post(_endpoint,{'action':'leave'});}catch(_){}
    }
    _closing=false;
    if(repaint&&mounted)setState((){});
  }
  Future<void> _join() async {
    if(_busy||_joined||_closing||s.offline||!s.foreground||s.api.token==null)return;
    setState((){_busy=true;_failed=false;_failureReason=null;_reconnects=0;_lastRestart=null;});
    final epoch=++_epoch;
    final bearer=s.api.token;
    _voiceBearer=bearer;
    bool joinRequested=false;
    bool capturing=true;
    try{
      // Configure native communication audio only after explicit join consent.
      // Never force a speaker route over a connected Bluetooth device.
      if(!kIsWeb&&defaultTargetPlatform==TargetPlatform.android){
        try{await Helper.setAndroidAudioConfiguration(AndroidAudioConfiguration.communication);}catch(_){}
      }
      if(!_stillCurrent(epoch,bearer)||!s.foreground)return;
      // No camera capture and no microphone request before this explicit tap.
      final stream=await navigator.mediaDevices.getUserMedia({
        'audio':{'echoCancellation':true,'noiseSuppression':true},
        'video':false,
      });
      if(!_stillCurrent(epoch,bearer)||!s.foreground){
        final tracks=stream.getTracks();
        for(final t in tracks){try{t.enabled=false;}catch(_){}}
        for(final t in tracks){try{await t.stop();}catch(_){}}
        try{await stream.dispose();}catch(_){}
        return;
      }
      if(stream.getAudioTracks().isEmpty){await stream.dispose();throw StateError('No microphone');}
      for(final track in stream.getAudioTracks()){track.enabled=false;}
      _local=stream;
      capturing=false;
      s.holdVoiceAudio(this);
      // Native routing is best effort; joining the room remains optional.
      try{await Helper.setSpeakerphoneOnButPreferBluetooth();}catch(_){}
      // Clear stale consent from an interrupted previous app instance.
      if(!_stillCurrent(epoch,bearer)||!s.foreground){await _leave();return;}
      await s.api.post(_endpoint,{'action':'leave'});
      if(!_stillCurrent(epoch,bearer)||!s.foreground){await _leave();return;}
      joinRequested=true;
      await s.api.post(_endpoint,{'action':'join'});
      if(!_stillCurrent(epoch,bearer)||!s.foreground){
        // Join may have committed while the app was leaving or backgrounded.
        // Clear that consent only with the original authenticated account.
        await _leave(inform:false);
        if(s.api.token==bearer){try{await s.api.post(_endpoint,{'action':'leave'});}catch(_){}}
        return;
      }
      _joined=true;_muted=true;_lastRoomVerified=_consentClock.elapsedMilliseconds;
      _timer=Timer.periodic(const Duration(seconds:2),(_)=>_tickVoice());
      unawaited(_poll());
    }catch(error){
      if(mounted&&epoch==_epoch){
        _failed=true;
        final message=error.toString().toLowerCase();
        _failureReason=capturing
            ?(message.contains('permission')||message.contains('notallowed')||message.contains('denied')?'permission':'microphone')
            :error is ApiException&&(error.status==401||error.status==403||error.status==409)?'closed':'signaling';
      }
      await _leave(inform:false);
      if(joinRequested&&s.api.token==bearer){
        try{await s.api.post(_endpoint,{'action':'leave'});}catch(_){}
      }
    }finally{
      if(mounted)setState(()=>_busy=false);
    }
  }
  Future<void> _send(String kind,Map<String,dynamic> payload,int generation) async {
    if(!_joined||_generation!=generation||_closing||_voiceBearer==null||s.api.token!=_voiceBearer)return;
    await s.api.post(_endpoint,{
      'action':'signal','kind':kind,'payload':payload,'generation':generation,
      'after':_cursor,
    });
  }
  Future<void> _flushIce() async {
    if(_sendingIce||!_joined||_closing)return;
    _sendingIce=true;
    final gen=_generation;
    try{
      while(_outgoingIce.isNotEmpty&&_joined&&!_closing&&gen==_generation){
        final item=_outgoingIce.first;
        await _send('ice',item,gen);
        if(gen!=_generation||_outgoingIce.isEmpty||!identical(_outgoingIce.first,item))break;
        _outgoingIce.removeAt(0);
      }
    }catch(_){/* Keep the candidate until the next poll/restart. */}
    finally{_sendingIce=false;}
  }
  Future<void> _restartIfNeeded() async {
    if(!_joined||!_peerJoined||_closing||_connected||_generation<0||_reconnects>=3||
        _voiceBearer==null||s.api.token!=_voiceBearer)return;
    final now=DateTime.now();
    if(!_failed&&(_connectingSince==null||now.difference(_connectingSince!)<const Duration(seconds:12)))return;
    if(_lastRestart!=null&&now.difference(_lastRestart!)<Duration(seconds:4*(1<<_reconnects)))return;
    _lastRestart=now;_reconnects++;
    await s.api.post(_endpoint,{'action':'restart','generation':_generation});
  }
  Future<void> _openPeer(Map<String,dynamic> state,int generation) async {
    final stream=_local;if(stream==null)return;
    final epoch=_epoch,bearer=_voiceBearer;
    final pc=await createPeerConnection({
      'iceServers':arr(state['ice_servers']).map(obj).toList(),
      'sdpSemantics':'unified-plan',
    });
    if(!_stillCurrent(epoch,bearer)||!s.foreground||!_joined||generation!=_generation){
      try{await pc.close();}catch(_){}
      try{await pc.dispose();}catch(_){}
      return;
    }
    _pc=pc;_connectingSince=DateTime.now();
    bool current()=>_stillCurrent(epoch,bearer)&&s.foreground&&_joined&&_pc==pc&&generation==_generation;
    pc.onConnectionState=(value){
      if(!current())return;
      setState((){
        _connected=value==RTCPeerConnectionState.RTCPeerConnectionStateConnected;
        _failed=value==RTCPeerConnectionState.RTCPeerConnectionStateFailed||value==RTCPeerConnectionState.RTCPeerConnectionStateDisconnected;
        if(_connected){_reconnects=0;_connectingSince=null;}
      });
    };
    pc.onIceCandidate=(candidate){
      final c=candidate.candidate;
      if(c==null||c.isEmpty||candidate.sdpMLineIndex==null)return;
      if(!current()||_outgoingIce.length>=80)return;
      _outgoingIce.add({'candidate':c,'sdpMid':candidate.sdpMid??'','sdpMLineIndex':candidate.sdpMLineIndex!});
      unawaited(_flushIce());
    };
    for(final track in stream.getAudioTracks()){
      if(!current())return;
      await pc.addTrack(track,stream);
    }
    if(current()&&state['initiator']==true){
      final offer=await pc.createOffer({'offerToReceiveAudio':true,'offerToReceiveVideo':false});
      if(!current())return;
      await pc.setLocalDescription(offer);
      if(!current())return;
      _offerSdp=offer.sdp??'';
      await _send('offer',{'sdp':_offerSdp!},generation);
      if(current())_offerSent=true;
    }
  }
  Future<void> _addRemoteDescription(RTCPeerConnection pc,String sdp,String kind,int signalId) async {
    if(_remoteDescriptionSignal!=signalId){
      await pc.setRemoteDescription(RTCSessionDescription(sdp,kind));
      if(_pc!=pc)return;
      _remoteDescription=true;_remoteDescriptionSignal=signalId;
    }
    while(_pc==pc&&_pendingIce.isNotEmpty){
      final ice=_pendingIce.first;
      await pc.addCandidate(ice);
      if(_pc!=pc||_pendingIce.isEmpty||!identical(_pendingIce.first,ice))return;
      _pendingIce.removeAt(0);
    }
  }
  Future<void> _poll() async {
    if(!_joined||_polling||_closing||!mounted)return;
    final bearer=_voiceBearer;
    final epoch=_epoch;
    if(bearer==null||s.api.token!=bearer||!s.foreground){await _leave(inform:false);return;}
    _polling=true;
    final muteRevision=_muteRevision;
    try{
      final state=await s.api.get('$_endpoint?after=$_cursor');
      if(!_stillCurrent(epoch,bearer)||!_joined)return;
      if(state['local_joined']!=true){
        _failed=true;_failureReason='closed';
        await _leave(inform:false);return;
      }
      _lastRoomVerified=_consentClock.elapsedMilliseconds;
      final gen=number(state['generation']);
      if(muteRevision==_muteRevision&&!_busy&&state['local_muted']==true&&!_muted){
        for(final t in _local?.getAudioTracks()??<MediaStreamTrack>[]){try{t.enabled=false;}catch(_){}}
        if(mounted)setState(()=>_muted=true);
      }
      if(gen!=_generation){
        await _closePeer();
        if(!_stillCurrent(epoch,bearer)||!_joined)return;
        _generation=gen;_cursor=0;_failed=false;
        // A changed generation invalidates every cursor from the old room.
        if(mounted)setState((){
          _peerJoined=state['peer_joined']==true;
          _peerMuted=state['peer_muted']!=false;
        });
        if(_peerJoined&&state['local_joined']==true)await _openPeer(state,gen);
        return; // next GET starts from zero and reads the new generation.
      }
      if(mounted)setState((){
        _peerJoined=state['peer_joined']==true;_peerMuted=state['peer_muted']!=false;
      });
      if(!_peerJoined){await _closePeer();return;}
      if(_pc==null)await _openPeer(state,gen);
      final pc=_pc;if(pc==null)return;
      // Retrying a lost POST response must resend exactly the same SDP, not
      // run native negotiation twice. Server accepts identical duplicates.
      if(!_offerSent&&_offerSdp!=null){
        await _send('offer',{'sdp':_offerSdp!},gen);
        if(!_stillCurrent(epoch,bearer)||_pc!=pc||gen!=_generation)return;
        _offerSent=true;
      }
      for(final raw in arr(state['signals'])){
        if(!_stillCurrent(epoch,bearer)||!_joined||_pc!=pc||gen!=_generation)return;
        final signal=obj(raw);final payload=obj(signal['payload']);
        final signalId=number(signal['id']);
        if(signalId<=_cursor)continue;
        final kind=signal['kind'];
        if(kind=='offer'||kind=='answer'){
          await _addRemoteDescription(pc,'${payload['sdp']??''}',kind as String,signalId);
          if(!_stillCurrent(epoch,bearer)||_pc!=pc||gen!=_generation)return;
          if(kind=='offer'){
            if(_answerSdp==null){
              final answer=await pc.createAnswer({'offerToReceiveAudio':true,'offerToReceiveVideo':false});
              if(!_stillCurrent(epoch,bearer)||_pc!=pc||gen!=_generation)return;
              await pc.setLocalDescription(answer);
              if(!_stillCurrent(epoch,bearer)||_pc!=pc||gen!=_generation)return;
              _answerSdp=answer.sdp??'';
            }
            await _send('answer',{'sdp':_answerSdp!},gen);
          }
        }else if(kind=='ice'){
          final ice=RTCIceCandidate('${payload['candidate']}',payload['sdpMid']?.toString(),
            number(payload['sdpMLineIndex']));
          if(_remoteDescription){await pc.addCandidate(ice);}else{
            if(_pendingIce.length>=160)throw StateError('Voice candidate limit');
            _pendingIce.add(ice);
          }
        }
        if(!_stillCurrent(epoch,bearer)||!_joined||_pc!=pc||gen!=_generation)return;
        _cursor=signalId;
      }
      unawaited(_flushIce());
      await _restartIfNeeded();
      if(!_connected&&_reconnects>=3&&_lastRestart!=null&&
          DateTime.now().difference(_lastRestart!)>=const Duration(seconds:20)){
        _failed=true;_failureReason='relay';
        await _leave();
      }
    }catch(error){
      if(!_stillCurrent(epoch,bearer)||!_joined)return;
      if(error is ApiException&&isTerminalVoiceError(error)){
        _failed=true;_failureReason='closed';
        await _leave(inform:false);return;
      }
      // A stale signaling generation is not a loss of user consent. Let
      // the next poll adopt the new generation rather than leaving the room.
      if(error is ApiException&&error.status==409&&error.message=='voice_peer_not_ready')return;
      if(mounted)setState((){_failed=true;_failureReason='signaling';});
      try{await _restartIfNeeded();}catch(_){}
    }finally{_polling=false;}
  }
  Future<void> _toggleMute() async {
    if(!_joined||_busy||_voiceBearer==null||s.api.token!=_voiceBearer)return;
    final epoch=_epoch;
    final bearer=_voiceBearer;
    final next=!_muted;
    _muteRevision++;
    // Mute locally before any network call; never fake a remote mute status.
    if(next){for(final t in _local?.getAudioTracks()??<MediaStreamTrack>[]){t.enabled=false;}}
    setState(()=>_busy=true);
    try{
      await s.api.post(_endpoint,{'action':'mute','muted':next});
      if(!_stillCurrent(epoch,bearer)||!_joined)return;
      for(final t in _local?.getAudioTracks()??<MediaStreamTrack>[]){t.enabled=!next;}
      setState(()=>_muted=next);
    }catch(_){
      if(_stillCurrent(epoch,bearer)&&_joined){
        for(final t in _local?.getAudioTracks()??<MediaStreamTrack>[]){t.enabled=false;}
        setState((){_muted=true;_failed=true;_failureReason='signaling';});
        try{await s.api.post(_endpoint,{'action':'mute','muted':true});}catch(_){}
      }
    }finally{if(mounted)setState(()=>_busy=false);}
  }
  @override void didChangeAppLifecycleState(AppLifecycleState state){
    if((state==AppLifecycleState.inactive&&_joined)||state==AppLifecycleState.hidden||state==AppLifecycleState.paused||state==AppLifecycleState.detached){
      unawaited(_leave());
    }
  }
  @override void dispose(){
    WidgetsBinding.instance.removeObserver(this);
    s.removeListener(_onSessionChanged);
    _timer?.cancel();
    unawaited(_leave(repaint:false));
    super.dispose();
  }
  @override Widget build(BuildContext context){
    final status=_failed?switch(_failureReason){
      'permission'=>s.tr('اسمح بالميكروفون من إعدادات الجهاز','Allow microphone access in device settings'),
      'microphone'=>s.tr('الميكروفون غير متاح • أعد المحاولة','Microphone unavailable • try again'),
      'closed'=>s.tr('الغرفة الصوتية مغلقة • أعد الانضمام','Voice room closed • rejoin'),
      'signaling'=>s.tr('تعذر الاتصال بخدمة الصوت • أعد المحاولة','Voice signaling unavailable • retry'),
      'relay'=>s.tr('تعذر إنشاء اتصال الصوت • أعد الانضمام','Could not establish audio connection • rejoin'),
      _=>s.tr('تعذر اتصال الصوت • أعد الانضمام','Voice unavailable • rejoin'),
    }:
      !_joined?s.tr('صوت اختياري · الميكروفون مغلق','Optional voice · mic off'):
      !_peerJoined?s.tr('في انتظار انضمام صديقك','Waiting for friend to join'):
      !_connected?s.tr('جارٍ توصيل الغرفة الصوتية','Connecting voice room'):
      _peerMuted?s.tr('صديقك كتم الميكروفون','Friend muted their mic'):
      s.tr('الصوت متصل • صديقك غير مكتوم','Voice connected • friend unmuted');
    return Container(
      padding:const EdgeInsets.symmetric(horizontal:10,vertical:3),
      decoration:BoxDecoration(color:PQColors.surface,
        border:Border(bottom:BorderSide(color:PQColors.gold.withValues(alpha:.25)))),
      child:Row(children:[
        Icon(_peerJoined&&_peerMuted?Icons.mic_off_rounded:Icons.headset_mic_rounded,
          size:18,color:PQColors.gold),
        const SizedBox(width:6),
        Expanded(child:Text(status,maxLines:2,style:const TextStyle(fontSize:11))),
        if(!_joined)TextButton(
          onPressed:_busy||_closing?null:_join,
          child:Text(s.tr('انضم للصوت','Join voice'))),
        if(_joined)...[
          IconButton(tooltip:_muted?s.tr('فتح الميكروفون','Unmute'):s.tr('كتم الميكروفون','Mute'),
            onPressed:_busy?null:_toggleMute,icon:Icon(_muted?Icons.mic_off:Icons.mic,
              color:_muted?Colors.orangeAccent:Colors.greenAccent)),
          IconButton(tooltip:s.tr('مغادرة الصوت','Leave voice'),onPressed:_busy?null:()=>unawaited(_leave()),
            icon:const Icon(Icons.call_end,color:Colors.redAccent)),
        ],
      ]),
    );
  }
}
