import 'package:flutter/material.dart';
import '../core/theme.dart';

/// Always reserves a visible action for each mission.
/// The backend remains the only authority for reward eligibility and claiming.
class PQMissionClaimButton extends StatelessWidget {
  const PQMissionClaimButton({
    super.key,
    required this.eligible,
    required this.claimed,
    required this.arabic,
    this.onClaim,
    this.compact=false,
  });

  final bool eligible, claimed, arabic;
  final VoidCallback? onClaim;
  final bool compact;

  @override
  Widget build(BuildContext context) {
    final canClaim = eligible && !claimed && onClaim != null;
    final title = compact
      ? claimed?(arabic?'تم':'Claimed')
        :canClaim?(arabic?'تحصيل':'Claim'):(arabic?'مقفل':'Locked')
      :claimed?(arabic?'تم تحصيل المكافأة':'Reward collected')
        :canClaim?(arabic?'تحصيل المكافأة':'Collect reward')
        :(arabic?'أكمل المهمة للتحصيل':'Complete to collect');
    return SizedBox(
      width: compact?91:double.infinity,
      child: FilledButton.icon(
        onPressed: canClaim ? onClaim : null,
        icon: Icon(
          claimed ? Icons.check_circle_rounded
              : canClaim ? Icons.redeem_rounded : Icons.lock_outline_rounded,
          size: compact?15:20,
        ),
        label: Text(title, maxLines: 1, overflow: TextOverflow.ellipsis),
        style: FilledButton.styleFrom(
          minimumSize: Size(compact?74:48,compact?38:48),
          padding:compact?const EdgeInsets.symmetric(horizontal:5):null,
          textStyle:compact?const TextStyle(fontSize:11,fontWeight:FontWeight.bold):null,
          backgroundColor: PQColors.actionGreen,
          foregroundColor: PQColors.background,
          disabledBackgroundColor: PQColors.surface,
          disabledForegroundColor: PQColors.muted,
          shape: RoundedRectangleBorder(
            borderRadius: BorderRadius.circular(12),
            side: BorderSide(
              color: canClaim ? PQColors.gold :
                  claimed ? PQColors.success.withValues(alpha: .55)
                      : PQColors.muted.withValues(alpha: .28),
              width: canClaim ? 2 : 1,
            ),
          ),
        ),
      ),
    );
  }
}
