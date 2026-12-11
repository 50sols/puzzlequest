import 'package:flutter/material.dart';

/// The confirmed percentage exposes an equally sized FULL brightness region
/// of one original panorama. Everything past the hard edge remains visible with a light dimming veil.
class WorldImageReveal extends StatelessWidget {
  const WorldImageReveal({super.key,required this.percent,required this.child});
  final int percent;
  final Widget child;
  double get fraction=>percent.clamp(0,100)/100.0;
  @override Widget build(BuildContext context){
    final edge=fraction;
    return ShaderMask(
      key:const ValueKey('world-image-progress-reveal'),
      blendMode:BlendMode.modulate,
      shaderCallback:(bounds)=>LinearGradient(
        begin:Alignment.centerLeft,end:Alignment.centerRight,
        colors:const [Colors.white,Colors.white,Color(0xFF898989),Color(0xFF898989)],
        stops:[0,edge,edge,1],
      ).createShader(bounds),
      child:child,
    );
  }
}
