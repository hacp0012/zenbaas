import 'dart:async';

import '../core/http_client.dart';
import '../core/zenbase_response.dart';
import '../models/push_models.dart';
import 'realtime_module.dart';

/// Sovereign FCM-like Push Notifications module for Pure Dart & Flutter apps.
///
/// Supports device registration (`zb_push_...`), topics, live WS/SSE delivery,
/// Store & Forward offline replay (`pending` + `ack`), UnifiedPush endpoints,
/// and backend sending via the dedicated `pushKey` (`zb_push_key_...`).
class PushModule {
  final ZenbaseHttpClient _http;
  final RealtimeModule _realtime;

  final StreamController<ZenbasePushMessage> _messageController =
      StreamController<ZenbasePushMessage>.broadcast();

  String? _currentToken;
  int _lastSeqSeen = 0;
  StreamSubscription<Map<String, dynamic>>? _channelSub;
  ZenbaseRealtimeChannel? _activeChannel;

  /// Creates a [PushModule].
  PushModule(this._http, this._realtime);

  /// The currently registered sovereign Push device token (`zb_push_...`), if any.
  String? get currentToken => _currentToken;

  /// Broadcast stream of incoming [ZenbasePushMessage] events (live + replayed).
  Stream<ZenbasePushMessage> get onMessage => _messageController.stream;

  /// Restores a persisted `zb_push_...` token from local storage.
  void setCurrentToken(String? token) {
    _currentToken = token;
    _realtime.setPushToken(token);
  }

  /// Fetches the application's public Push configuration (VAPID public key & capabilities).
  Future<ZenbaseResponse<ZenbasePushConfig>> getConfig() {
    return _http.request<ZenbasePushConfig>(
      'GET',
      '/push/config',
      parser: (raw) => ZenbasePushConfig.fromJson(
        Map<String, dynamic>.from(raw as Map),
      ),
    );
  }

  /// Registers (or refreshes) this device and returns its sovereign `zb_push_...` token.
  Future<ZenbaseResponse<ZenbasePushDevice>> getToken({
    String platform = 'android',
    String? deviceName,
    String? existingToken,
    Map<String, dynamic>? metadata,
  }) async {
    final response = await _http.request<ZenbasePushDevice>(
      'POST',
      '/push/register',
      body: <String, dynamic>{
        'platform': platform,
        if (deviceName != null) 'device_name': deviceName,
        if (existingToken != null || _currentToken != null)
          'existing_token': existingToken ?? _currentToken,
        if (metadata != null) 'metadata': metadata,
      },
      parser: (raw) => ZenbasePushDevice.fromJson(
        Map<String, dynamic>.from(raw as Map),
      ),
    );

    if (response.isSuccess && response.data != null) {
      _currentToken = response.data!.token;
      _lastSeqSeen = response.data!.lastSeqAcked;
      _realtime.setPushToken(_currentToken);
    }

    return response;
  }

  /// Subscribes this device (or [deviceToken]) to a Push [topic].
  Future<ZenbaseResponse<List<String>>> subscribeToTopic(
    String topic, {
    String? deviceToken,
  }) {
    final token = deviceToken ?? _currentToken;
    if (token == null || token.isEmpty) {
      return Future.value(
        const ZenbaseResponse<List<String>>.failure(
          'Aucun token Push actif. Appelez getToken() au préalable.',
        ),
      );
    }

    return _http.request<List<String>>(
      'POST',
      '/push/topics/subscribe',
      body: <String, dynamic>{
        'token': token,
        'topic': topic,
      },
      parser: (raw) {
        final map = Map<String, dynamic>.from(raw as Map);
        final list =
            map['topics'] is List ? map['topics'] as List<dynamic> : const <dynamic>[];
        return list.map((e) => e.toString()).toList();
      },
    );
  }

  /// Unsubscribes this device (or [deviceToken]) from a Push [topic].
  Future<ZenbaseResponse<List<String>>> unsubscribeFromTopic(
    String topic, {
    String? deviceToken,
  }) {
    final token = deviceToken ?? _currentToken;
    if (token == null || token.isEmpty) {
      return Future.value(
        const ZenbaseResponse<List<String>>.failure('Aucun token Push actif.'),
      );
    }

    return _http.request<List<String>>(
      'POST',
      '/push/topics/unsubscribe',
      body: <String, dynamic>{
        'token': token,
        'topic': topic,
      },
      parser: (raw) {
        final map = Map<String, dynamic>.from(raw as Map);
        final list =
            map['topics'] is List ? map['topics'] as List<dynamic> : const <dynamic>[];
        return list.map((e) => e.toString()).toList();
      },
    );
  }

  /// Fetches queued Store & Forward messages that arrived while offline.
  Future<ZenbaseResponse<List<ZenbasePushMessage>>> getPendingMessages({
    String? deviceToken,
    int? sinceSeq,
    int limit = 50,
  }) {
    final token = deviceToken ?? _currentToken;
    if (token == null || token.isEmpty) {
      return Future.value(
        const ZenbaseResponse<List<ZenbasePushMessage>>.failure(
          'Aucun token Push actif.',
        ),
      );
    }

    return _http.request<List<ZenbasePushMessage>>(
      'GET',
      '/push/pending',
      query: <String, dynamic>{
        'token': token,
        'since_seq': sinceSeq ?? _lastSeqSeen,
        'limit': limit,
      },
      parser: (raw) {
        if (raw is! List) {
          return const <ZenbasePushMessage>[];
        }
        return raw
            .whereType<Map<dynamic, dynamic>>()
            .map(
              (item) => ZenbasePushMessage.fromJson(
                Map<String, dynamic>.from(item),
              ),
            )
            .toList();
      },
    );
  }

  /// Acknowledges delivered messages to advance `last_seq_acked`.
  Future<ZenbaseResponse<int>> ack({
    List<String>? messageIds,
    int? upToSeq,
    String? deviceToken,
  }) {
    final token = deviceToken ?? _currentToken;
    if (token == null || token.isEmpty) {
      return Future.value(
        const ZenbaseResponse<int>.failure('Aucun token Push actif.'),
      );
    }

    return _http.request<int>(
      'POST',
      '/push/ack',
      body: <String, dynamic>{
        'token': token,
        if (messageIds != null) 'message_ids': messageIds,
        if (upToSeq != null) 'up_to_seq': upToSeq,
      },
      parser: (raw) =>
          raw is Map && raw['acked'] is num ? (raw['acked'] as num).toInt() : 0,
    );
  }

  /// Connects to `push:<token>` over WebSocket, replays offline Store & Forward
  /// messages, and emits every notification to [onMessage].
  Future<void> startListening({
    String? deviceToken,
    bool autoAck = true,
    bool replayPending = true,
  }) async {
    final token = deviceToken ?? _currentToken;
    if (token == null || token.isEmpty) {
      throw StateError(
        'Aucun token Push actif. Appelez zb.push.getToken() avant startListening().',
      );
    }

    await stopListening();

    final seenIds = <String>{};

    void deliver(ZenbasePushMessage msg) {
      if (seenIds.contains(msg.id)) {
        return;
      }
      seenIds.add(msg.id);
      if (msg.seq > _lastSeqSeen) {
        _lastSeqSeen = msg.seq;
      }
      if (!_messageController.isClosed) {
        _messageController.add(msg);
      }
      if (autoAck && msg.id.isNotEmpty) {
        unawaited(ack(deviceToken: token, messageIds: <String>[msg.id]));
      }
    }

    _realtime.setPushToken(token);
    final channel = _realtime.channel('push:$token');
    _activeChannel = channel;

    _channelSub = channel.pushStream.listen((raw) {
      deliver(ZenbasePushMessage.fromJson(raw));
    });

    await channel.subscribe();

    if (replayPending) {
      final pending = await getPendingMessages(
        deviceToken: token,
        sinceSeq: _lastSeqSeen,
      );
      if (pending.isSuccess && pending.data != null) {
        for (final msg in pending.data!) {
          deliver(msg);
        }
      }
    }
  }

  /// Stops listening to the live Push channel without unregistering the device.
  Future<void> stopListening() async {
    await _channelSub?.cancel();
    _channelSub = null;
    _activeChannel?.unsubscribe();
    _activeChannel = null;
  }

  /// Sends a Push notification (requires `pushKey: 'zb_push_key_...'` or authorized server key).
  Future<ZenbaseResponse<ZenbasePushSendReport>> send({
    required Map<String, dynamic> to,
    ZenbasePushNotification? notification,
    Map<String, dynamic> data = const <String, dynamic>{},
    int? ttl,
    String priority = 'normal',
  }) {
    return _http.request<ZenbasePushSendReport>(
      'POST',
      '/push/send',
      body: <String, dynamic>{
        'to': to,
        if (notification != null) 'notification': notification.toJson(),
        if (data.isNotEmpty) 'data': data,
        if (ttl != null) 'ttl': ttl,
        'priority': priority,
      },
      parser: (raw) => ZenbasePushSendReport.fromJson(
        Map<String, dynamic>.from(raw as Map),
      ),
    );
  }

  /// Unregisters the device from Zenbase Push and stops live listening.
  Future<ZenbaseResponse<bool>> unregister({String? deviceToken}) async {
    final token = deviceToken ?? _currentToken;
    if (token == null || token.isEmpty) {
      return const ZenbaseResponse<bool>.failure('Aucun token Push actif.');
    }

    await stopListening();

    final res = await _http.request<bool>(
      'DELETE',
      '/push/devices/${Uri.encodeComponent(token)}',
      parser: (raw) => raw is Map && raw['deleted'] == true,
    );

    if (token == _currentToken) {
      _currentToken = null;
      _realtime.setPushToken(null);
    }

    return res;
  }

  /// Releases subscriptions and closes the message stream.
  Future<void> dispose() async {
    await stopListening();
    await _messageController.close();
  }
}
