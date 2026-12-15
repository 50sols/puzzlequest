import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:puzzlequest_game/core/api.dart';
import 'package:puzzlequest_game/core/session.dart';
import 'package:puzzlequest_game/core/theme.dart';
import 'package:puzzlequest_game/screens/screens.dart';

void main(){
  // This exercises the real route build and disposal, not just construction
  // of ScreenPage. Authenticated data, gameplay assets and touch interactions
  // are covered separately by their focused fixtures/device acceptance.
  for(final arabic in [false,true]){
    for(var id=1;id<=42;id++){
      testWidgets('route $id builds and disposes in ${arabic?'AR/RTL':'EN/LTR'} offline entry state',(tester)async{
        SharedPreferences.setMockInitialValues({});
        final api=ApiClient(client:MockClient((_)async=>http.Response('{}',503)));
        final session=PuzzleSession(client:api)..arabic=arabic..offline=true;
        tester.view.devicePixelRatio=1;
        tester.view.physicalSize=const Size(390,844);
        try{
          await tester.pumpWidget(MaterialApp(
            theme:puzzleTheme(arabic),locale:Locale(arabic?'ar':'en'),
            supportedLocales:const [Locale('ar'),Locale('en')],
            localizationsDelegates:GlobalMaterialLocalizations.delegates,
            home:ScreenPage(session:session,id:id)));
          await tester.pump();
          expect(find.byType(Scaffold),findsWidgets);
          expect(tester.takeException(),isNull,reason:'route $id initial render');
          await tester.pumpWidget(const SizedBox.shrink());
          await tester.pump();
          expect(tester.takeException(),isNull,reason:'route $id disposal');
        }finally{
          await tester.pumpWidget(const SizedBox.shrink());
          session.dispose();
          tester.view.resetPhysicalSize();tester.view.resetDevicePixelRatio();
        }
      });
    }
  }
}
