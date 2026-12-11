import 'package:flutter/material.dart';

/// Home-only illustrated actions. All ad progress is painted by Flutter;
/// there are deliberately no rasterized numerals in either action.
class HomePlayButton extends StatelessWidget {
  const HomePlayButton({
    super.key,
    required this.height,
    required this.onPressed,
    required this.label,
  });
  final double height;
  final VoidCallback? onPressed;
  final String label;

  @override
  Widget build(BuildContext context) => Semantics(
    button: true,
    enabled: onPressed != null,
    label: label,
    child: Material(color: Colors.transparent, child: InkWell(
      key: const ValueKey('home-play-cta'),
      onTap: onPressed,
      borderRadius: BorderRadius.circular(height * .5),
      child: Opacity(
        opacity: onPressed == null ? .55 : 1,
        child: Container(
          height: height,
          width: double.infinity,
          padding: EdgeInsets.symmetric(horizontal: height * .1),
          decoration: BoxDecoration(
            borderRadius: BorderRadius.circular(height * .5),
            border: Border.all(color: const Color(0xFFFFD05B), width: 2.5),
            gradient: const LinearGradient(
              begin: Alignment.topCenter,
              end: Alignment.bottomCenter,
              colors: [
                Color(0xFFFFEC88), Color(0xFFFFBA0B),
                Color(0xFFF18C00), Color(0xFFFFC03D),
              ],
              stops: [0, .34, .82, 1],
            ),
            boxShadow: const [
              BoxShadow(color: Color(0x887E2C9A), blurRadius: 9, spreadRadius: 1),
              BoxShadow(color: Color(0x66FFAB00), blurRadius: 12),
            ],
          ),
          child: Row(mainAxisAlignment: MainAxisAlignment.center, children: [
            Icon(Icons.play_arrow_rounded,
              size: height * .58, color: const Color(0xFF5A1E81),
              shadows: const [Shadow(color: Colors.white70, blurRadius: 6)]),
            SizedBox(width: height * .035),
            Flexible(child: FittedBox(fit: BoxFit.scaleDown, child: Text(
              label,
              maxLines: 1,
              style: TextStyle(
                color: Colors.white, fontWeight: FontWeight.w900,
                fontSize: height * .44,
                shadows: const [
                  Shadow(color: Color(0xFF6D2852), offset: Offset(1, 2), blurRadius: 3),
                ],
              ),
            ))),
          ]),
        ),
      ),
    )),
  );
}

/// One independent touch target for the *server verified* offline task.
/// Both parts of the counter, including the separator, are dynamic text.
class HomeOfflineButton extends StatelessWidget {
  const HomeOfflineButton({
    super.key,
    required this.height,
    required this.label,
    required this.verified,
    required this.requiredViews,
    required this.onPressed,
    this.complete = false,
    this.unlocked = false,
    this.preparing = false,
    this.downloading = false,
    this.downloadPercent = 0,
    this.tapKey,
  });
  final double height;
  final String label;
  final int verified, requiredViews, downloadPercent;
  final bool complete, unlocked, preparing, downloading;
  final VoidCallback? onPressed;
  final Key? tapKey;

  @override
  Widget build(BuildContext context) {
    final progress = '$verified/$requiredViews';
    final stateText = complete ? 'Downloaded' :
      unlocked ? 'Unlocked' : progress;
    return Semantics(
      button: true,
      enabled: onPressed != null,
      label: '$label — $stateText',
      child: Material(color: Colors.transparent, child: InkWell(
        key: tapKey,
        borderRadius: BorderRadius.circular(height * .43),
        onTap: onPressed,
        child: Opacity(
          opacity: complete || unlocked ? 1 : .88,
          child: Container(
            height: height,
            width: double.infinity,
            padding: EdgeInsets.symmetric(horizontal: height * .08),
            decoration: BoxDecoration(
              borderRadius: BorderRadius.circular(height * .43),
              border: Border.all(
                color: complete || unlocked
                  ? const Color(0xFFFFD970) : const Color(0xFFFFBB31),
                width: 2.5,
              ),
              gradient: const LinearGradient(
                begin: Alignment.topCenter, end: Alignment.bottomCenter,
                colors: [
                  Color(0xFF9B3BE5), Color(0xFF5A1788),
                  Color(0xFF330D5F), Color(0xFF7B24AF),
                ],
                stops: [0, .25, .78, 1],
              ),
              boxShadow: const [
                BoxShadow(color: Color(0x88491BA1), blurRadius: 10, spreadRadius: 1),
              ],
            ),
            child: Row(children: [
              SizedBox(
                width: height * .58,
                child: Icon(
                  complete ? Icons.offline_pin_rounded : Icons.wifi_off_rounded,
                  color: complete ? const Color(0xFF9DFFBA) : Colors.white,
                  size: height * .42,
                  shadows: const [Shadow(color: Color(0xFFEF3349), blurRadius: 4)],
                ),
              ),
              Expanded(child: Column(
                mainAxisAlignment: MainAxisAlignment.center,
                children: [
                  FittedBox(fit: BoxFit.scaleDown, child: Text(
                    label,
                    maxLines: 1,
                    style: TextStyle(
                      fontSize: height * .27,
                      fontWeight: FontWeight.w900,
                      color: Colors.white,
                      shadows: const [Shadow(color: Color(0xFF18062C), blurRadius: 4)],
                    ),
                  )),
                  SizedBox(height: height * .035),
                  if (preparing || downloading)
                    SizedBox(height: height * .23, child: Row(
                      mainAxisAlignment: MainAxisAlignment.center,
                      children: [
                        SizedBox(width: height * .16, height: height * .16,
                          child: const CircularProgressIndicator(
                            color: Color(0xFFFFD261), strokeWidth: 2)),
                        SizedBox(width: height * .07),
                        if (downloading) Text('$downloadPercent%',
                          textDirection: TextDirection.ltr,
                          style: TextStyle(color: const Color(0xFFFFD261),
                            fontWeight: FontWeight.bold, fontSize: height * .17)),
                      ],
                    ))
                  else Container(
                    constraints: BoxConstraints(minHeight: height * .26),
                    padding: EdgeInsets.symmetric(horizontal: height * .09),
                    decoration: BoxDecoration(
                      color: const Color(0xFF1C0E2D),
                      borderRadius: BorderRadius.circular(height * .2),
                      border: Border.all(color: const Color(0xFFE9B83A), width: 1),
                    ),
                    child: Row(mainAxisAlignment: MainAxisAlignment.center, children: [
                      Icon(complete ? Icons.check_circle_rounded :
                        unlocked ? Icons.download_done_rounded :
                        Icons.smart_display_rounded,
                        color: const Color(0xFFFFE4A0), size: height * .20),
                      SizedBox(width: height * .06),
                      Flexible(child: FittedBox(fit: BoxFit.scaleDown,
                        child: Directionality(
                          textDirection: TextDirection.ltr,
                          child: Text(complete ? '✓' : unlocked ? '✓' : progress,
                            key: const ValueKey('home-offline-counter'),
                            style: TextStyle(
                              color: const Color(0xFFFFD45B),
                              fontWeight: FontWeight.w900,
                              fontSize: height * .21,
                            ),
                          ),
                        ),
                      )),
                    ]),
                  ),
                ],
              )),
            ]),
          ),
        ),
      )),
    );
  }
}
