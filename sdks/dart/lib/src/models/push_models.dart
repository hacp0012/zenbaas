/// Public Push configuration returned by `GET /api/v1/push/config`.
class ZenbasePushConfig {
  final bool enabled;
  final String? vapidPublicKey;
  final bool allowWebPush;
  final bool allowWsPush;
  final bool allowUnifiedPush;

  const ZenbasePushConfig({
    required this.enabled,
    required this.vapidPublicKey,
    required this.allowWebPush,
    required this.allowWsPush,
    required this.allowUnifiedPush,
  });

  factory ZenbasePushConfig.fromJson(Map<String, dynamic> json) {
    final caps = json['capabilities'] is Map
        ? Map<String, dynamic>.from(json['capabilities'] as Map)
        : const <String, dynamic>{};

    return ZenbasePushConfig(
      enabled: json['enabled'] == true,
      vapidPublicKey: json['vapid_public_key']?.toString(),
      allowWebPush: caps['web_push'] == true,
      allowWsPush: caps['ws_push'] == true,
      allowUnifiedPush: caps['unifiedpush'] == true,
    );
  }
}

/// Registered sovereign Push device returned by `POST /api/v1/push/register`.
class ZenbasePushDevice {
  final String deviceId;
  final String token;
  final String platform;
  final String? deviceName;
  final String? userId;
  final List<String> topics;
  final int lastSeqAcked;
  final String? unifiedPushEndpoint;

  const ZenbasePushDevice({
    required this.deviceId,
    required this.token,
    required this.platform,
    this.deviceName,
    this.userId,
    this.topics = const <String>[],
    this.lastSeqAcked = 0,
    this.unifiedPushEndpoint,
  });

  factory ZenbasePushDevice.fromJson(Map<String, dynamic> json) {
    final rawTopics =
        json['topics'] is List ? json['topics'] as List<dynamic> : const <dynamic>[];

    return ZenbasePushDevice(
      deviceId: (json['device_id'] ?? '').toString(),
      token: (json['token'] ?? '').toString(),
      platform: (json['platform'] ?? 'ws').toString(),
      deviceName: json['device_name']?.toString(),
      userId: json['user_id']?.toString(),
      topics: rawTopics.map((e) => e.toString()).toList(),
      lastSeqAcked: (json['last_seq_acked'] as num?)?.toInt() ?? 0,
      unifiedPushEndpoint: json['unifiedpush_endpoint']?.toString(),
    );
  }
}

/// Visual notification metadata attached to a Push message.
class ZenbasePushNotification {
  final String? title;
  final String? body;
  final String? icon;
  final String? clickAction;

  const ZenbasePushNotification({
    this.title,
    this.body,
    this.icon,
    this.clickAction,
  });

  factory ZenbasePushNotification.fromJson(Map<String, dynamic> json) {
    return ZenbasePushNotification(
      title: json['title']?.toString(),
      body: json['body']?.toString(),
      icon: json['icon']?.toString(),
      clickAction: json['click_action']?.toString(),
    );
  }

  Map<String, dynamic> toJson() {
    return <String, dynamic>{
      if (title != null) 'title': title,
      if (body != null) 'body': body,
      if (icon != null) 'icon': icon,
      if (clickAction != null) 'click_action': clickAction,
    };
  }
}

/// Incoming sovereign Push message (live WS/SSE or replayed from Store & Forward).
class ZenbasePushMessage {
  final String id;
  final int seq;
  final ZenbasePushNotification notification;
  final Map<String, dynamic> data;
  final String priority;
  final String? timestamp;

  const ZenbasePushMessage({
    required this.id,
    required this.seq,
    required this.notification,
    this.data = const <String, dynamic>{},
    this.priority = 'normal',
    this.timestamp,
  });

  factory ZenbasePushMessage.fromJson(Map<String, dynamic> json) {
    return ZenbasePushMessage(
      id: (json['id'] ?? '').toString(),
      seq: (json['seq'] as num?)?.toInt() ?? 0,
      notification: ZenbasePushNotification.fromJson(
        json['notification'] is Map
            ? Map<String, dynamic>.from(json['notification'] as Map)
            : const <String, dynamic>{},
      ),
      data: json['data'] is Map
          ? Map<String, dynamic>.from(json['data'] as Map)
          : const <String, dynamic>{},
      priority: (json['priority'] ?? 'normal').toString(),
      timestamp: json['timestamp']?.toString() ?? json['created_at']?.toString(),
    );
  }
}

/// Delivery report returned by `POST /api/v1/push/send`.
class ZenbasePushSendReport {
  final String batchId;
  final int targeted;
  final int deliveredLive;
  final int dispatchedWebPush;
  final int queued;
  final int failed;
  final int prunedDevices;

  const ZenbasePushSendReport({
    required this.batchId,
    required this.targeted,
    required this.deliveredLive,
    required this.dispatchedWebPush,
    required this.queued,
    required this.failed,
    required this.prunedDevices,
  });

  factory ZenbasePushSendReport.fromJson(Map<String, dynamic> json) {
    return ZenbasePushSendReport(
      batchId: (json['batch_id'] ?? '').toString(),
      targeted: (json['targeted'] as num?)?.toInt() ?? 0,
      deliveredLive: (json['delivered_live'] as num?)?.toInt() ?? 0,
      dispatchedWebPush: (json['dispatched_webpush'] as num?)?.toInt() ?? 0,
      queued: (json['queued'] as num?)?.toInt() ?? 0,
      failed: (json['failed'] as num?)?.toInt() ?? 0,
      prunedDevices: (json['pruned_devices'] as num?)?.toInt() ?? 0,
    );
  }
}
