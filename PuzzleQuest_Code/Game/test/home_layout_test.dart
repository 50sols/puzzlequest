import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/core/session.dart';
import 'package:puzzlequest_game/core/theme.dart';
import 'package:puzzlequest_game/screens/screens.dart';
import 'package:puzzlequest_game/widgets/home_action_buttons.dart';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  setUp(() {
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger
      .setMockMethodCallHandler(const MethodChannel('plugins.flutter.io/google_mobile_ads'),
        (call) async => null);
  });
  for (final width in [320.0, 390.0]) {
    for (final height in [568.0, 844.0]) {
      for (final arabic in [false, true]) {
      testWidgets('Home fits $width x $height, Arabic: $arabic without scrolling', (tester) async {
        tester.view.physicalSize = Size(width, height);
        tester.view.devicePixelRatio = 1;
        addTearDown(tester.view.resetPhysicalSize);
        addTearDown(tester.view.resetDevicePixelRatio);
        final session = PuzzleSession()..arabic = arabic;
        await tester.pumpWidget(MaterialApp(theme: puzzleTheme(arabic),
          home: Directionality(textDirection: arabic ? TextDirection.rtl : TextDirection.ltr,
            child: ScreenPage(session: session, id: 2))));
        final context = tester.element(find.byType(ScreenPage));
        final providers = tester.widgetList<Image>(find.byType(Image))
            .map((image) => image.image).toList();
        await tester.runAsync(() async {
          for (final provider in providers) {
            await precacheImage(provider, context);
          }
        });
        await tester.pump();
        expect(tester.takeException(), isNull);
        final title = find.byKey(const ValueKey('home-current-world-title'));
        expect(tester.getSize(title).width, greaterThan(100));
        expect(find.byKey(const ValueKey('home-world-carousel')),findsOneWidget);
        expect(find.byKey(const ValueKey('home-collection-world-carousel')),findsOneWidget);
        expect(find.byType(SingleChildScrollView),findsNothing);
        // Owner-locked placement: picture → side-by-side Play and offline task → collection strip → persistent footer.
        final picture=find.byKey(const ValueKey('home-world-carousel'));
        final play=find.byType(HomePlayButton);
        final strip=find.byKey(const ValueKey('home-collection-world-carousel'));
        expect(find.byKey(const ValueKey('home-open-world-green_valley')),findsOneWidget);
        expect(tester.getBottomLeft(picture).dy,
          lessThanOrEqualTo(tester.getTopLeft(play).dy+2));
        expect(tester.getBottomLeft(play).dy,
          lessThanOrEqualTo(tester.getTopLeft(strip).dy+2));
        final download=find.byKey(const ValueKey('download-world-green_valley'));
        expect(download,findsOneWidget);
        // The locked offline action remains independently tappable, with dynamic progress.
        expect(find.text('0/35'),findsOneWidget);
        expect(find.text(arabic?'العبها أوفلاين':'Play offline'),findsOneWidget);
        expect(find.text(arabic?'شاهد إعلانات':'Watch ads'),findsNothing);
        expect(tester.widget<InkWell>(download).onTap,isNotNull);
        // Independent offline and Play artwork must have the same measured height.
        expect((tester.getSize(download).height-tester.getSize(play).height).abs(),
          lessThan(0.5));
        expect(tester.getTopLeft(download).dy,
          lessThanOrEqualTo(tester.getBottomLeft(play).dy+2));
        expect(tester.getBottomLeft(download).dy,
          greaterThanOrEqualTo(tester.getTopLeft(play).dy-2));
        if (arabic) {
          expect(tester.getTopLeft(download).dx,
            lessThan(tester.getTopLeft(play).dx));
        } else {
          expect(tester.getTopLeft(download).dx,
            greaterThan(tester.getTopLeft(play).dx));
        }
        final footer=find.byKey(const ValueKey('game-footer'));
        expect(footer,findsOneWidget);
        // No second home shortcuts bar: each destination has one label.
        expect(find.text(arabic?'المحفظة':'Wallet'),findsOneWidget);
        expect(find.text(arabic?'المتجر':'Shop'),findsOneWidget);
        expect(find.descendant(of:footer,
          matching:find.text(arabic?'الترتيب':'Rank')),findsNothing);
        expect(find.byKey(const ValueKey('home-ranking-button')),findsOneWidget);
        expect(find.byKey(const ValueKey('home-collection-open-green_valley')),findsOneWidget);
        expect(tester.getBottomLeft(strip).dy,
          lessThanOrEqualTo(tester.getTopLeft(find.byKey(const ValueKey('game-footer'))).dy+2));
        await tester.pumpWidget(const SizedBox());
        session.dispose();
      });
      }
    }
  }
}
