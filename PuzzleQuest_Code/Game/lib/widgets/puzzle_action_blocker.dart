import 'package:flutter/material.dart';

/// Blocks user input and Android back navigation while foreground work runs.
/// The permanent banner lives outside this route and is not disturbed.
class PuzzleActionBlocker extends StatelessWidget {
  const PuzzleActionBlocker({super.key,required this.busy,
    required this.label,required this.child});
  final bool busy;
  final String label;
  final Widget child;

  @override Widget build(BuildContext context)=>PopScope(
    canPop:!busy,
    child:Stack(fit:StackFit.expand,children:[
      child,
      if(busy)...[
        const ModalBarrier(dismissible:false,color:Color(0xB9000000)),
        Center(child:Material(
          color:const Color(0xFF1E1743),elevation:8,
          borderRadius:BorderRadius.circular(18),
          child:Semantics(liveRegion:true,label:label,
            child:Padding(
              padding:const EdgeInsets.symmetric(horizontal:28,vertical:24),
              child:Column(mainAxisSize:MainAxisSize.min,children:[
                const CircularProgressIndicator(),
                const SizedBox(height:16),
                Text(label,textAlign:TextAlign.center,
                  style:const TextStyle(color:Colors.white,
                    fontWeight:FontWeight.w700,fontSize:15)),
              ]),
            )),
        )),
      ],
    ]),
  );
}
