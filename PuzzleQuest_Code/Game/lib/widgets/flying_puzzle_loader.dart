import 'dart:math' as math;
import 'package:flutter/material.dart';

/// Animated independent jigsaw silhouettes (not a solid puzzle logo).
/// Animation is purely decorative: the progress bar tracks real content I/O.
class FlyingPuzzleLoader extends StatefulWidget {
  const FlyingPuzzleLoader({super.key,this.reduceMotion=false});
  final bool reduceMotion;

  @override State<FlyingPuzzleLoader> createState()=>_FlyingPuzzleLoaderState();
}
class _FlyingPuzzleLoaderState extends State<FlyingPuzzleLoader>
    with SingleTickerProviderStateMixin {
  late final AnimationController _controller=AnimationController(
    vsync:this,duration:const Duration(milliseconds:2800));
  @override void initState(){
    super.initState();
    if(!widget.reduceMotion)_controller.repeat();
  }
  @override void didUpdateWidget(covariant FlyingPuzzleLoader oldWidget){
    super.didUpdateWidget(oldWidget);
    if(widget.reduceMotion){_controller.stop();}else if(!_controller.isAnimating){
      _controller.repeat();
    }
  }
  @override void dispose(){_controller.dispose();super.dispose();}

  @override Widget build(BuildContext context) {
    final noMotion=widget.reduceMotion||MediaQuery.disableAnimationsOf(context);
    if(noMotion && _controller.isAnimating){_controller.stop();}
    return SizedBox(height:115,width:260,
      child:AnimatedBuilder(animation:_controller,builder:(context,_) =>
        CustomPaint(
          key:const ValueKey('flying-puzzle-pieces'),
          painter:_FlyingPiecesPainter(noMotion?0:_controller.value),
          size:const Size(260,115))));
  }
}

class _FlyingPiecesPainter extends CustomPainter {
  const _FlyingPiecesPainter(this.tick);
  final double tick;
  static const colors=<Color>[
    Color(0xFFFFCB4F),Color(0xFF54D4A6),Color(0xFFB68BFD),
    Color(0xFF81C9FF),Color(0xFFED7FA7),Color(0xFFF4AA6F),
  ];

  Path _jigsaw(double size) {
    final w=size,notch=w*.22,mid=w/2;
    return Path()
      ..moveTo(0,0)
      ..lineTo(mid-notch,0)
      ..cubicTo(mid-notch*.55,-notch*.7,mid+notch*.55,-notch*.7,mid+notch,0)
      ..lineTo(w,0)
      ..lineTo(w,mid-notch)
      ..cubicTo(w+notch*.8,mid-notch*.6,w+notch*.8,mid+notch*.6,w,mid+notch)
      ..lineTo(w,w)
      ..lineTo(mid+notch,w)
      ..cubicTo(mid+notch*.5,w-notch*.7,mid-notch*.5,w-notch*.7,mid-notch,w)
      ..lineTo(0,w)
      ..lineTo(0,mid+notch)
      ..cubicTo(notch*.8,mid+notch*.6,notch*.8,mid-notch*.6,0,mid-notch)
      ..close();
  }

  @override void paint(Canvas canvas,Size canvasSize) {
    final random=math.Random(20261129);
    for(var index=0;index<13;index++){
      final w=19.0+random.nextDouble()*11;
      final x=25+random.nextDouble()*(canvasSize.width-65);
      final y=22+random.nextDouble()*(canvasSize.height-58);
      final wave=tick*math.pi*2+index*1.72;
      final dx=math.sin(wave+index)*13;
      final dy=math.cos(wave*.9+index*1.3)*17;
      final angle=math.sin(wave*.85+index)*.38;
      canvas.save();
      canvas.translate(x+dx,y+dy);
      canvas.rotate(angle);
      final path=_jigsaw(w);
      canvas.drawShadow(path,Colors.black.withValues(alpha:.3),4,true);
      final shade=colors[index%colors.length];
      canvas.drawPath(path,Paint()..color=shade.withValues(alpha:.9));
      canvas.drawPath(path,Paint()
        ..style=PaintingStyle.stroke..strokeWidth=1.3
        ..color=Colors.white.withValues(alpha:.75));
      canvas.restore();
    }
  }
  @override bool shouldRepaint(_FlyingPiecesPainter old)=>old.tick!=tick;
}
