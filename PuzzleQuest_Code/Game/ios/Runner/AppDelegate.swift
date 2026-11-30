import Flutter
import UIKit
import UserNotifications

@main
@objc class AppDelegate: FlutterAppDelegate {
  override func application(_ application: UIApplication,
                            didFinishLaunchingWithOptions launchOptions: [UIApplication.LaunchOptionsKey: Any]?) -> Bool {
    if let flutterController = window?.rootViewController as? FlutterViewController {
      let notifications = FlutterMethodChannel(
        name: "puzzlequest/notifications", binaryMessenger: flutterController.binaryMessenger)
      notifications.setMethodCallHandler { call, result in
        switch call.method {
        case "status":
          UNUserNotificationCenter.current().getNotificationSettings { settings in
            DispatchQueue.main.async {
              result(settings.authorizationStatus == .authorized ||
                     settings.authorizationStatus == .provisional)
            }
          }
        case "request":
          UNUserNotificationCenter.current().requestAuthorization(
            options: [.alert, .badge, .sound]
          ) { granted, _ in
            DispatchQueue.main.async {
              if granted { application.registerForRemoteNotifications() }
              result(granted)
            }
          }
        default:
          result(FlutterMethodNotImplemented)
        }
      }
    }
    GeneratedPluginRegistrant.register(with: self)
    return super.application(application, didFinishLaunchingWithOptions: launchOptions)
  }
}
