import 'dart:math' as math;

/// Bounded, local-only measurements. No identifiers, URLs, tokens, request
/// payloads, or player information. No invented CPU or battery percentages.
class MobilePerformanceDiagnostics {
  int _frames=0,_over60HzBudget=0,_frameMicros=0,_maxFrameMicros=0;
  int _requests=0,_optional=0,_failed=0,_cancelled=0,_requestMicros=0,_maxRequestMicros=0,_bytes=0;
  void recordFrame(int microseconds){
    if(microseconds<0)return;
    _frames++;_frameMicros+=microseconds;
    _maxFrameMicros=math.max(_maxFrameMicros,microseconds);
    if(microseconds>16667)_over60HzBudget++;
  }
  void recordRequest({required int microseconds,required bool background,
      required bool success,required bool cancelled,required int responseBytes}){
    _requests++;if(background)_optional++;
    if(cancelled){_cancelled++;}else if(!success){_failed++;}
    final elapsed=math.max(0,microseconds);
    _requestMicros+=elapsed;_maxRequestMicros=math.max(_maxRequestMicros,elapsed);
    _bytes+=math.max(0,responseBytes);
  }
  Map<String,num> snapshotAndReset(){
    final result=<String,num>{
      'frame_count':_frames,'frames_over_60hz_budget':_over60HzBudget,
      if(_frames>0)'mean_frame_ms':_frameMicros/_frames/1000,
      if(_frames>0)'max_frame_ms':_maxFrameMicros/1000,
      'request_count':_requests,'optional_requests':_optional,
      'failed_requests':_failed,'cancelled_requests':_cancelled,
      'response_bytes':_bytes,
      if(_requests>0)'mean_request_ms':_requestMicros/_requests/1000,
      if(_requests>0)'max_request_ms':_maxRequestMicros/1000,
    };
    _frames=0;_over60HzBudget=0;_frameMicros=0;_maxFrameMicros=0;
    _requests=0;_optional=0;_failed=0;_cancelled=0;
    _requestMicros=0;_maxRequestMicros=0;_bytes=0;
    return result;
  }
}
