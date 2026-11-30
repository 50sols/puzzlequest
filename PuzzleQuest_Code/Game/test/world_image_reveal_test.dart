import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/widgets/world_image_reveal.dart';

void main(){
  for(final value in [0,11,50,100]){
    testWidgets('Panorama reveals exactly $value percent',(tester) async {
      await tester.pumpWidget(MaterialApp(home:Scaffold(body:Center(
        child:WorldImageReveal(percent:value,
          child:const ColoredBox(color:Colors.white,
            child:SizedBox(width:200,height:100)))))));
      expect(tester.widget<WorldImageReveal>(find.byType(WorldImageReveal)).fraction,value/100);
      expect(tester.widget<ShaderMask>(find.byType(ShaderMask)).blendMode,BlendMode.modulate);
      expect(tester.takeException(),isNull);
    });
  }
}
