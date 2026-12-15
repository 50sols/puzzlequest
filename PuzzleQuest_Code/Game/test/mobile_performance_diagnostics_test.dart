import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/core/mobile_performance_diagnostics.dart';

void main(){
  test('diagnostics aggregate only counts, timing and bytes and reset',(){
    final d=MobilePerformanceDiagnostics();
    d.recordFrame(8000);d.recordFrame(20000);
    d.recordRequest(microseconds:100000,background:true,success:true,cancelled:false,responseBytes:100);
    d.recordRequest(microseconds:200000,background:false,success:false,cancelled:true,responseBytes:0);
    final data=d.snapshotAndReset();
    expect(data['frame_count'],2);
    expect(data['frames_over_60hz_budget'],1);
    expect(data['mean_frame_ms'],14);
    expect(data['request_count'],2);
    expect(data['optional_requests'],1);
    expect(data['cancelled_requests'],1);
    expect(data['failed_requests'],0);
    expect(data['mean_request_ms'],150);
    expect(data['response_bytes'],100);
    expect(d.snapshotAndReset()['request_count'],0);
  });
}
