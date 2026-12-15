import 'dart:async';

/// One foreground-only clock for optional session/root/route work.
/// Gameplay clocks, voice signaling and OTP deadlines deliberately stay separate.
/// Each task has its own interval and in-flight guard; no catch-up burst.
class ForegroundScheduler {
  final Map<Object,Map<String,_ScheduledTask>> _owners={};
  Timer? _timer;
  bool _foreground=true,_disposed=false;
  int _tick=0;
  void register(Object owner,String name,{
    required int Function() seconds,
    required Future<void> Function() run,
    bool Function()? enabled,
  }){
    if(_disposed)return;
    final tasks=_owners.putIfAbsent(owner,()=>{});
    final existing=tasks[name];
    if(existing!=null){
      // Keep cadence and the in-flight guard across screen rebuilds.
      existing.seconds=seconds;existing.run=run;existing.enabled=enabled;
    }else{
      tasks[name]=_ScheduledTask(seconds,run,enabled,_tick);
    }
    _ensureTimer();
  }
  void remove(Object owner){
    _owners.remove(owner);
    if(_owners.isEmpty){_timer?.cancel();_timer=null;}
  }
  void setForeground(bool value){
    if(_disposed||_foreground==value)return;
    _foreground=value;
    if(!value){_timer?.cancel();_timer=null;}
    else {
      // Resume does not replay missed ticks; callers can explicitly refresh.
      for(final tasks in _owners.values){
        for(final task in tasks.values){task.lastTick=_tick;}
      }
      _ensureTimer();
    }
  }
  void _ensureTimer(){
    if(_disposed||!_foreground||_owners.isEmpty||_timer!=null)return;
    _timer=Timer.periodic(const Duration(seconds:1),(_)=>_advance());
  }
  void _advance(){
    if(_disposed||!_foreground)return;
    _tick++;
    final owners=List<Object>.of(_owners.keys);
    for(final owner in owners){
      final tasks=_owners[owner];if(tasks==null)continue;
      for(final task in List<_ScheduledTask>.of(tasks.values)){
        if(_disposed||!_foreground)return;
        if(!identical(_owners[owner],tasks)||!tasks.containsValue(task))continue;
        if(task.running||_tick-task.lastTick<task.seconds().clamp(1,3600))continue;
        if(task.enabled?.call()==false)continue;
        task.lastTick=_tick;task.running=true;
        unawaited(Future<void>.sync(task.run).catchError((Object _){})
          .whenComplete(()=>task.running=false));
      }
    }
  }
  void dispose(){
    _disposed=true;_timer?.cancel();_timer=null;_owners.clear();
  }
}
class _ScheduledTask {
  _ScheduledTask(this.seconds,this.run,this.enabled,this.lastTick);
  int Function() seconds;
  Future<void> Function() run;
  bool Function()? enabled;
  int lastTick;
  bool running=false;
}
