import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/widgets/persistent_banner_layout.dart';

class _TrackedFooter extends StatefulWidget {
  const _TrackedFooter({required this.onMount});
  final VoidCallback onMount;

  @override
  State<_TrackedFooter> createState() => _TrackedFooterState();
}

class _TrackedFooterState extends State<_TrackedFooter> {
  @override
  void initState() {
    super.initState();
    widget.onMount();
  }

  @override
  Widget build(BuildContext context) => const SizedBox(
    key: ValueKey('persistent-footer'),
    height: 56,
    child: ColoredBox(color: Colors.black),
  );
}

void main() {
  testWidgets('footer survives navigation and all route content remains above it',
      (tester) async {
    var mountCount = 0;
    await tester.pumpWidget(MaterialApp(
      builder: (context, navigator) => PersistentBannerLayout(
        body: navigator!,
        footer: _TrackedFooter(onMount: () => mountCount++),
      ),
      home: Scaffold(
        body: Builder(builder: (context) => Center(
          child: TextButton(
            onPressed: () => Navigator.of(context).push(
              MaterialPageRoute<void>(builder: (_) => const Scaffold(
                body: Center(child: Text('Gameplay route')),
              )),
            ),
            child: const Text('Open gameplay'),
          ),
        )),
      ),
    ));

    expect(mountCount, 1);
    expect(find.byKey(const ValueKey('persistent-footer')), findsOneWidget);
    await tester.tap(find.text('Open gameplay'));
    await tester.pumpAndSettle();
    expect(find.text('Gameplay route'), findsOneWidget);
    expect(find.byKey(const ValueKey('persistent-footer')), findsOneWidget);
    expect(mountCount, 1, reason: 'The banner must not reload on route change');

    final footerTop = tester.getTopLeft(
        find.byKey(const ValueKey('persistent-footer'))).dy;
    final navigatorBottom = tester.getBottomLeft(find.byType(Navigator)).dy;
    expect(navigatorBottom, lessThanOrEqualTo(footerTop));
  });

  testWidgets('without eligible ads, navigation uses the full body height',
      (tester) async {
    await tester.pumpWidget(const MaterialApp(
      home: Scaffold(body: PersistentBannerLayout(
        body: SizedBox.expand(key: ValueKey('page-body')),
      )),
    ));
    expect(find.byKey(const ValueKey('persistent-footer')), findsNothing);
    expect(find.byKey(const ValueKey('page-body')), findsOneWidget);
  });
}
