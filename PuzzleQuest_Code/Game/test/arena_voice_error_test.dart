import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/core/api.dart';
import 'package:puzzlequest_game/widgets/arena_voice_panel.dart';

void main(){
  test('voice watchdog expires even when the signaling request never returns',(){
    expect(voiceConsentExpired(24999,0),isFalse);
    expect(voiceConsentExpired(25000,0),isTrue);
    expect(voiceConsentExpired(40000,20000),isFalse);
  });
  test('voice generation conflicts do not revoke microphone consent',(){
    expect(isTerminalVoiceError(const ApiException(409,'voice_peer_not_ready')),isFalse);
    expect(isTerminalVoiceError(const ApiException(409,'voice_signal_already_sent')),isFalse);
    expect(isTerminalVoiceError(const ApiException(503,'temporary')),isFalse);
    expect(isTerminalVoiceError(const ApiException(429,'throttled')),isFalse);
  });
  test('actual room closure, lost consent and authorization close local audio',(){
    expect(isTerminalVoiceError(const ApiException(409,'voice_room_closed')),isTrue);
    expect(isTerminalVoiceError(const ApiException(409,'voice_consent_required')),isTrue);
    expect(isTerminalVoiceError(const ApiException(401,'unauthorized')),isTrue);
    expect(isTerminalVoiceError(const ApiException(403,'forbidden')),isTrue);
    expect(isTerminalVoiceError(const ApiException(404,'not found')),isTrue);
    expect(isTerminalVoiceError(const ApiException(410,'gone')),isTrue);
  });
}
