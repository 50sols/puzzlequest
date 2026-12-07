import Flutter
import UIKit
import UserNotifications

@main
@objc class AppDelegate: FlutterAppDelegate {
  // APNs custom notification sounds must be inside the app bundle or the
  // app's Library/Sounds directory. The Flutter asset is checked in from the
  // same original WAV as Android's notification channel sound.
  private func installPushSound() {
    let key = FlutterDartProject.lookupKey(forAsset: "assets/sounds/puzzlequest_chime.wav")
    let paths = [
      Bundle.main.bundleURL.appendingPathComponent("Frameworks/App.framework").appendingPathComponent(key),
      Bundle.main.bundleURL.appendingPathComponent(key)
    ]
    guard let source = paths.first(where: { FileManager.default.fileExists(atPath: $0.path) }) else {
      return
    }
    guard let library = FileManager.default.urls(for: .libraryDirectory, in: .userDomainMask).first else {
      return
    }
    let directory = library.appendingPathComponent("Sounds", isDirectory: true)
    do {
      try FileManager.default.createDirectory(at: directory, withIntermediateDirectories: true)
      let destination = directory.appendingPathComponent("puzzlequest_chime.wav")
      try Data(contentsOf: source).write(to: destination, options: .atomic)
    } catch {
      // Failure to install a custom tone must never prevent app startup.
    }
  }

  override func application(_ application: UIApplication,
                            didFinishLaunchingWithOptions launchOptions: [UIApplication.LaunchOptionsKey: Any]?) -> Bool {
    installPushSound()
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
