// lib/modules/home/views/home_view.dart
import 'dart:ui' show ImageFilter;
import 'package:flutter/foundation.dart' show listEquals;
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:get/get.dart';
import 'package:liveapp/services/live_eligibility_service.dart';
import 'package:liveapp/services/app_settings_service.dart';
import 'package:liveapp/services/auth_service.dart';
import 'package:liveapp/services/storage_service.dart';

import '../../../../app/theme/brand.dart';
import '../../../../app/games/game_build.dart';
import '../../../../app/widgets/animated_background.dart';
import '../../../../app/widgets/talkee_logo.dart';
import '../../../../app/routes/app_routes.dart';
import '../../../../app/widgets/haptics.dart';
import '../../games/fortune_wheel/services/fortune_wheel_preload_service.dart';
import '../../games/fortune_wheel/widgets/fortune_wheel_panel.dart';
import '../../Live/views/live_preflight_sheet.dart';
import '../../calls/controllers/call_controller.dart';
import '../../calls/controllers/live_users_controller.dart';
import '../../notifications/widgets/bell_badge_btn.dart';
import '../../calls/views/live_users_view.dart';
import '../../dashboard/views/dashboard_page.dart';
import '../widgets/capsule_orb_nav_bar.dart';
import '../pages/rooms_page.dart';
import '../pages/settings_page.dart';
import '../controllers/home_controller.dart';

class HomeView extends GetView<HomeController> {
  const HomeView({super.key});

  @override
  Widget build(BuildContext context) {
    final u = controller.auth.currentUser!;
    final mq = MediaQuery.of(context);
    final reduceMotion = mq.disableAnimations || mq.accessibleNavigation;

    return _HomeShell(
      userName: u.name,
      reduceMotion: reduceMotion,
      onLogout: () async {
        Haptics.medium();
        await controller.logout();
        Get.offAllNamed(Routes.login);
      },
      onGoLive: () async {
        Haptics.medium();
        await showLivePreflightSheet(context, initialTitle: 'Live on Talkieo');
      },
    );
  }
}

class _HomeShell extends StatefulWidget {
  final String userName;
  final bool reduceMotion;
  final Future<void> Function() onLogout;
  final Future<void> Function() onGoLive;

  const _HomeShell({
    required this.userName,
    required this.reduceMotion,
    required this.onLogout,
    required this.onGoLive,
  });

  @override
  State<_HomeShell> createState() => _HomeShellState();
}

class _HomeShellState extends State<_HomeShell> {
  final _page = PageController();
  _HomeTab _selectedTab = _HomeTab.rooms;
  List<_HomeTab> _visibleTabs = const [];
  bool _syncingPages = false;
  bool _handlingExitPrompt = false;
  bool _fortuneDialogVisible = false;
  String? _fortuneAutoOpenDate;
  Worker? _fortuneSnapshotWorker;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted) return;
      if (Get.isRegistered<AppCallController>()) {
        Get.find<AppCallController>().ensureMinimizedCallOverlay();
      }
      if (!gamesInBinary || !Get.isRegistered<FortuneWheelPreloadService>())
        return;
      final fortune = Get.find<FortuneWheelPreloadService>();
      _fortuneSnapshotWorker = ever(
        fortune.snapshot,
        (_) => _scheduleFortuneWheelAutoOpen(),
      );
      _scheduleFortuneWheelAutoOpen();
    });
  }

  PremiumThemeTokens _tokens() {
    final settings = Get.find<AppSettingsService>();
    return getPremiumThemeTokens(settings.activePremiumThemeVariant);
  }

  @override
  void dispose() {
    _fortuneSnapshotWorker?.dispose();
    _page.dispose();
    super.dispose();
  }

  void _scheduleFortuneWheelAutoOpen() {
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!gamesInBinary || !mounted || _fortuneDialogVisible) return;
      if (!Get.isRegistered<FortuneWheelPreloadService>()) return;
      if (Get.isRegistered<AppCallController>() &&
          Get.find<AppCallController>().hasActiveCall)
        return;

      final settings = Get.find<AppSettingsService>();
      final snapshot = Get.find<FortuneWheelPreloadService>().snapshot.value;
      if (!settings.fortuneWheelEnabled ||
          snapshot == null ||
          snapshot.freeSpinsRemaining <= 0 ||
          _fortuneAutoOpenDate == snapshot.spunForDate) {
        return;
      }

      _fortuneAutoOpenDate = snapshot.spunForDate;
      _openFortuneWheelDialog();
    });
  }

  Future<void> _openFortuneWheelDialog() async {
    if (!gamesInBinary || !mounted || _fortuneDialogVisible) return;
    _fortuneDialogVisible = true;
    await showFortuneWheelDialog(context, freeSpinOnly: true);
    _fortuneDialogVisible = false;
  }

  @override
  Widget build(BuildContext context) {
    final mq = MediaQuery.of(context);
    final bgCtl = AnimatedBackgroundController();
    final appSettings = Get.find<AppSettingsService>();
    final tokens = _tokens();

    return Obx(() {
      final tabs = _buildTabs(appSettings);
      final visibleTabs = tabs.map((tab) => tab.id).toList(growable: false);
      final selectedIndex = visibleTabs.indexOf(_selectedTab);
      final safeIndex = selectedIndex < 0 ? 0 : selectedIndex;
      _selectedTab = visibleTabs[safeIndex];

      if (!listEquals(_visibleTabs, visibleTabs)) {
        _visibleTabs = visibleTabs;
        // The selected tab may now occupy a different PageView index.
        _syncingPages = true;
        WidgetsBinding.instance.addPostFrameCallback((_) {
          if (!mounted || !identical(_visibleTabs, visibleTabs)) return;
          if (_page.hasClients) {
            _page.jumpToPage(visibleTabs.indexOf(_selectedTab));
          }
          _syncingPages = false;
        });
      }

      return PopScope(
        canPop: false,
        onPopInvokedWithResult: (didPop, _) async {
          if (didPop || _handlingExitPrompt) return;
          _handlingExitPrompt = true;
          try {
            final shouldExit = await _showExitPrompt(context);
            if (shouldExit == true) {
              await SystemNavigator.pop();
            }
          } finally {
            _handlingExitPrompt = false;
          }
        },
        child: Scaffold(
          extendBody: true,
          extendBodyBehindAppBar: true,
          backgroundColor: tokens.backgroundGradient.first,
          appBar: _GlassAppBar(
            userName: widget.userName,
            currentIndex: safeIndex,
            onLogout: widget.onLogout,
            onGoLive: widget.onGoLive,
          ),
          body: Stack(
            children: [
              Positioned.fill(child: AnimatedBackground(controller: bgCtl)),
              Positioned.fill(
                top: kToolbarHeight + mq.padding.top,
                bottom: 0,
                child: PageView.custom(
                  controller: _page,
                  physics: const BouncingScrollPhysics(),
                  onPageChanged: (i) {
                    if (_syncingPages || tabs[i].id == _selectedTab) return;
                    Haptics.selection();
                    setState(() => _selectedTab = tabs[i].id);
                  },
                  childrenDelegate: SliverChildBuilderDelegate(
                    (context, i) => KeyedSubtree(
                      key: ValueKey(tabs[i].id),
                      child: tabs[i].pageBuilder(i == safeIndex),
                    ),
                    childCount: tabs.length,
                    findChildIndexCallback: (key) {
                      final index = visibleTabs.indexOf(
                        (key as ValueKey<_HomeTab>).value,
                      );
                      return index < 0 ? null : index;
                    },
                  ),
                ),
              ),
              Positioned(
                left: 0,
                right: 0,
                bottom: mq.padding.bottom + 6,
                child: Obx(() {
                  Get.find<StorageService>().userRevision.value;
                  final canLive =
                      Get.find<LiveEligibilityService>().canGoLive.value;
                  final hostRoomsEnabled =
                      Get.find<AuthService>()
                          .currentUser
                          ?.hostProfile
                          ?.anyRoomsEnabled ??
                      true;
                  return Padding(
                    padding: const EdgeInsets.symmetric(horizontal: 10),
                    child: CapsuleOrbNavBar(
                      key: ObjectKey(_visibleTabs),
                      items: tabs
                          .map(
                            (tab) =>
                                GlassTabItem(icon: tab.icon, label: tab.label),
                          )
                          .toList(growable: false),
                      currentIndex: safeIndex,
                      onChanged: (i) {
                        if (i != safeIndex) HapticFeedback.selectionClick();
                        setState(() => _selectedTab = tabs[i].id);
                        _page.animateToPage(
                          i,
                          duration: const Duration(milliseconds: 420),
                          curve: Curves.easeOutCubic,
                        );
                      },
                      showGoLive:
                          appSettings.anyLiveCreationEnabled &&
                          hostRoomsEnabled,
                      activeAccent: tokens.primaryButtonGradient.first,
                      inactiveIcon: tokens.textSecondary.withValues(alpha: .86),
                      goLiveColor: tokens.dangerColor,
                      onGoLive:
                          canLive &&
                                  appSettings.anyLiveCreationEnabled &&
                                  hostRoomsEnabled
                              ? widget.onGoLive
                              : null,
                    ),
                  );
                }),
              ),
            ],
          ),
        ),
      );
    });
  }

  Future<bool?> _showExitPrompt(BuildContext context) {
    final tokens = _tokens();
    return showDialog<bool>(
      context: context,
      barrierDismissible: true,
      builder: (context) {
        return Dialog(
          backgroundColor: Colors.transparent,
          insetPadding: const EdgeInsets.symmetric(horizontal: 22),
          child: ClipRRect(
            borderRadius: BorderRadius.circular(30),
            child: BackdropFilter(
              filter: ImageFilter.blur(sigmaX: 18, sigmaY: 18),
              child: Container(
                padding: const EdgeInsets.fromLTRB(20, 20, 20, 18),
                decoration: BoxDecoration(
                  gradient: LinearGradient(
                    begin: Alignment.topLeft,
                    end: Alignment.bottomRight,
                    colors: [
                      tokens.cardGradient.first.withOpacity(.96),
                      tokens.cardGradient.last.withOpacity(.92),
                    ],
                  ),
                  borderRadius: BorderRadius.circular(30),
                  border: Border.all(color: tokens.borderColor.withOpacity(.9)),
                  boxShadow: [
                    BoxShadow(
                      color: tokens.glowColor.withOpacity(.18),
                      blurRadius: 28,
                      offset: const Offset(0, 18),
                    ),
                  ],
                ),
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Container(
                      width: 52,
                      height: 52,
                      decoration: BoxDecoration(
                        borderRadius: BorderRadius.circular(18),
                        gradient: LinearGradient(
                          colors: tokens.primaryButtonGradient,
                        ),
                      ),
                      child: Icon(
                        Icons.exit_to_app_rounded,
                        color: tokens.textPrimary,
                        size: 26,
                      ),
                    ),
                    const SizedBox(height: 16),
                    Text(
                      'Exit Talkieo?',
                      style: Theme.of(context).textTheme.titleLarge?.copyWith(
                        color: tokens.textPrimary,
                        fontWeight: FontWeight.w900,
                      ),
                    ),
                    const SizedBox(height: 8),
                    Text(
                      'You are on the main screen. Do you want to close the app now?',
                      style: TextStyle(
                        color: tokens.textSecondary.withOpacity(.92),
                        fontWeight: FontWeight.w600,
                        height: 1.45,
                      ),
                    ),
                    const SizedBox(height: 18),
                    Row(
                      children: [
                        Expanded(
                          child: OutlinedButton(
                            onPressed: () => Navigator.of(context).pop(false),
                            style: OutlinedButton.styleFrom(
                              foregroundColor: tokens.textPrimary,
                              side: BorderSide(
                                color: tokens.borderColor.withOpacity(.9),
                              ),
                              padding: const EdgeInsets.symmetric(vertical: 14),
                              shape: RoundedRectangleBorder(
                                borderRadius: BorderRadius.circular(18),
                              ),
                            ),
                            child: const Text('Stay'),
                          ),
                        ),
                        const SizedBox(width: 12),
                        Expanded(
                          child: FilledButton(
                            onPressed: () => Navigator.of(context).pop(true),
                            style: FilledButton.styleFrom(
                              backgroundColor: tokens.dangerColor,
                              foregroundColor: Colors.white,
                              padding: const EdgeInsets.symmetric(vertical: 14),
                              shape: RoundedRectangleBorder(
                                borderRadius: BorderRadius.circular(18),
                              ),
                            ),
                            child: const Text('Exit'),
                          ),
                        ),
                      ],
                    ),
                  ],
                ),
              ),
            ),
          ),
        );
      },
    );
  }

  List<_HomeTabSpec> _buildTabs(AppSettingsService settings) {
    return [
      if (settings.videoRoomsEnabled || settings.audioRoomsEnabled)
        _HomeTabSpec(
          id: _HomeTab.rooms,
          icon: Icons.meeting_room_rounded,
          label: 'Rooms',
          pageBuilder: (_) => const RoomsPage(bottomPadding: 120),
        ),
      if (settings.hostCallingEnabled)
        _HomeTabSpec(
          id: _HomeTab.liveUsers,
          icon: Icons.people_alt_rounded,
          label: 'Live Users',
          pageBuilder: (_) => const LiveUsersView(),
        ),
      if (settings.dashboardEnabled)
        _HomeTabSpec(
          id: _HomeTab.dashboard,
          icon: Icons.workspace_premium_rounded,
          label: 'Dashboard',
          pageBuilder: (isActive) =>
              DashboardPage(bottomPadding: 120, isActive: isActive),
        ),
      _HomeTabSpec(
        id: _HomeTab.settings,
        icon: Icons.tune_rounded,
        label: 'Settings',
        pageBuilder: (_) => const SettingsPage(bottomPadding: 120),
      ),
    ];
  }
}

enum _HomeTab { rooms, liveUsers, dashboard, settings }

class _HomeTabSpec {
  const _HomeTabSpec({
    required this.id,
    required this.icon,
    required this.label,
    required this.pageBuilder,
  });

  final _HomeTab id;
  final IconData icon;
  final String label;
  final Widget Function(bool isActive) pageBuilder;
}

/* ───────────────────────── AppBar ───────────────────────── */

class _GlassAppBar extends StatelessWidget implements PreferredSizeWidget {
  final String userName;
  final int currentIndex;
  final Future<void> Function() onLogout;
  final Future<void> Function() onGoLive;

  const _GlassAppBar({
    required this.userName,
    required this.currentIndex,
    required this.onLogout,
    required this.onGoLive,
  });

  @override
  Size get preferredSize => const Size.fromHeight(kToolbarHeight);

  @override
  Widget build(BuildContext context) {
    final liveUsersController = Get.find<LiveUsersController>();

    return Obx(() {
      Get.find<StorageService>().userRevision.value;
      final tokens = getPremiumThemeTokens(
        Get.find<AppSettingsService>().activePremiumThemeVariant,
      );
      final canGoLive = Get.find<LiveEligibilityService>().canGoLive.value;
      final showAvailabilityToggle =
          (canGoLive || liveUsersController.isHost) &&
          liveUsersController.canToggleHostAvailability;

      return AppBar(
        automaticallyImplyLeading: false,
        backgroundColor: Colors.transparent,
        elevation: 0,
        scrolledUnderElevation: 0,
        surfaceTintColor: Colors.transparent,
        titleSpacing: 12,
        title: Row(
          children: [
            Hero(
              tag: 'brand.logo',
              child: TalkeeLogo(
                size: 28,
                showWordmark: true,
                wordmarkBelow: false,
                wordmarkStyle: Theme.of(
                  context,
                ).textTheme.titleMedium?.copyWith(
                  fontWeight: FontWeight.w800,
                  color: tokens.textPrimary,
                ),
              ),
            ),
            const Spacer(),
          ],
        ),
        actions: [
          if (showAvailabilityToggle)
            Padding(
              padding: const EdgeInsets.only(right: 4),
              child: Center(
                child: Obx(() {
                  final visibilityEnabled =
                      liveUsersController.hostVisibilityEnabled;
                  final appearsLive = liveUsersController.hostAppearsLive;
                  final busy = liveUsersController.togglingHostStatus.value;
                  return Row(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Icon(
                        appearsLive
                            ? Icons.wifi_tethering_rounded
                            : visibilityEnabled
                            ? Icons.sync_rounded
                            : Icons.wifi_tethering_off_rounded,
                        color:
                            visibilityEnabled
                                ? tokens.primaryButtonGradient.first
                                : tokens.textSecondary.withValues(alpha: .84),
                        size: 18,
                      ),
                      const SizedBox(width: 6),
                      Switch.adaptive(
                        value: visibilityEnabled,
                        onChanged:
                            busy ||
                                    !liveUsersController
                                        .canToggleHostAvailability
                                ? null
                                : (_) => liveUsersController.toggleHostStatus(),
                        activeColor: tokens.primaryButtonGradient.first,
                      ),
                    ],
                  );
                }),
              ),
            ),
          const BellBadgeButton(),
        ],
        flexibleSpace: ClipRect(
          child: BackdropFilter(
            filter: ImageFilter.blur(sigmaX: 10, sigmaY: 10),
            child: Container(
              decoration: BoxDecoration(
                gradient: LinearGradient(
                  begin: Alignment.topLeft,
                  end: Alignment.bottomRight,
                  colors: [
                    tokens.cardGradient.first.withValues(alpha: .84),
                    tokens.cardGradient.last.withValues(alpha: .72),
                  ],
                ),
                border: Border(
                  bottom: BorderSide(
                    color: tokens.borderColor.withValues(alpha: .72),
                  ),
                ),
              ),
            ),
          ),
        ),
      );
    });
  }
}
