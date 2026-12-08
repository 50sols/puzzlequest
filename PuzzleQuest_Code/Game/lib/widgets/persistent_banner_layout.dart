import 'package:flutter/material.dart';

/// Hosts the Navigator above a single persistent banner. Pages and gameplay
/// must never create their own AdWidget or overlay the banner's touch target.
class PersistentBannerLayout extends StatelessWidget {
  const PersistentBannerLayout({super.key, required this.body, this.footer});

  final Widget body;
  final Widget? footer;

  @override
  Widget build(BuildContext context) => Column(children: [
    Expanded(child: MediaQuery.removePadding(
      context: context,
      // When the banner is present, only its SafeArea owns the system bar.
      // Page-level SafeAreas must not reserve the bottom inset a second time.
      removeBottom: footer != null,
      child: body,
    )),
    if (footer != null)
      SafeArea(top: false, child: footer!),
  ]);
}
