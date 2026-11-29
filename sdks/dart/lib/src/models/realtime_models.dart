import 'database_models.dart';

/// Connection status of the Zenbase Realtime WebSocket client.
enum ZenbaseRealtimeStatus {
  disconnected,
  connecting,
  connected,
  reconnecting,
  error,
}

/// Capabilities advertised by the Realtime ticket returned by Laravel.
class ZenbaseRealtimeCapabilities {
  final bool db;
  final bool presence;
  final bool broadcast;

  const ZenbaseRealtimeCapabilities({
    required this.db,
    required this.presence,
    required this.broadcast,
  });

  factory ZenbaseRealtimeCapabilities.fromJson(Map<String, dynamic> json) {
    return ZenbaseRealtimeCapabilities(
      db: json['db'] == true,
      presence: json['presence'] == true,
      broadcast: json['broadcast'] == true,
    );
  }
}

/// Signed short-lived ticket returned by `POST /api/v1/realtime/token`.
class ZenbaseRealtimeToken {
  final String token;
  final String wsUrl;
  final String sseUrl;
  final String expiresAt;
  final int ttlSeconds;
  final ZenbaseRealtimeCapabilities capabilities;

  const ZenbaseRealtimeToken({
    required this.token,
    required this.wsUrl,
    required this.sseUrl,
    required this.expiresAt,
    required this.ttlSeconds,
    required this.capabilities,
  });

  factory ZenbaseRealtimeToken.fromJson(Map<String, dynamic> json) {
    return ZenbaseRealtimeToken(
      token: (json['token'] ?? '').toString(),
      wsUrl: (json['ws_url'] ?? '').toString(),
      sseUrl: (json['sse_url'] ?? '').toString(),
      expiresAt: (json['expires_at'] ?? '').toString(),
      ttlSeconds: (json['ttl_seconds'] as num?)?.toInt() ?? 300,
      capabilities: ZenbaseRealtimeCapabilities.fromJson(
        json['capabilities'] is Map
            ? Map<String, dynamic>.from(json['capabilities'] as Map)
            : const <String, dynamic>{},
      ),
    );
  }
}

/// Database mutation event pushed over WebSocket or SSE.
class ZenbaseRealtimeDbEvent {
  final String channel;
  final String event;
  final String collection;
  final String? recordId;
  final ZenbaseDocument? record;
  final String timestamp;

  const ZenbaseRealtimeDbEvent({
    required this.channel,
    required this.event,
    required this.collection,
    required this.recordId,
    required this.record,
    required this.timestamp,
  });

  factory ZenbaseRealtimeDbEvent.fromJson(Map<String, dynamic> json) {
    return ZenbaseRealtimeDbEvent(
      channel: (json['channel'] ?? '').toString(),
      event: (json['event'] ?? '').toString(),
      collection: (json['collection'] ?? '').toString(),
      recordId: json['record_id']?.toString(),
      record: json['record'] is Map
          ? ZenbaseDocument.fromJson(
              Map<String, dynamic>.from(json['record'] as Map),
            )
          : null,
      timestamp: (json['timestamp'] ?? '').toString(),
    );
  }
}

/// Ephemeral broadcast event received on a `broadcast:<room>` channel.
class ZenbaseRealtimeBroadcastEvent {
  final String channel;
  final String event;
  final Map<String, dynamic> payload;
  final String? senderConnectionId;
  final String? senderUserId;
  final String timestamp;

  const ZenbaseRealtimeBroadcastEvent({
    required this.channel,
    required this.event,
    required this.payload,
    this.senderConnectionId,
    this.senderUserId,
    required this.timestamp,
  });

  factory ZenbaseRealtimeBroadcastEvent.fromJson(Map<String, dynamic> json) {
    final sender = json['sender'] is Map
        ? Map<String, dynamic>.from(json['sender'] as Map)
        : const <String, dynamic>{};

    return ZenbaseRealtimeBroadcastEvent(
      channel: (json['channel'] ?? '').toString(),
      event: (json['event'] ?? '').toString(),
      payload: json['payload'] is Map
          ? Map<String, dynamic>.from(json['payload'] as Map)
          : const <String, dynamic>{},
      senderConnectionId: sender['connection_id']?.toString(),
      senderUserId: sender['user_id']?.toString(),
      timestamp: (json['timestamp'] ?? '').toString(),
    );
  }
}

/// Single online member entry in a `presence:<room>` channel.
class ZenbasePresenceMember {
  final String key;
  final String connectionId;
  final Map<String, dynamic>? user;
  final Map<String, dynamic> state;
  final String joinedAt;

  const ZenbasePresenceMember({
    required this.key,
    required this.connectionId,
    required this.user,
    required this.state,
    required this.joinedAt,
  });

  factory ZenbasePresenceMember.fromJson(Map<String, dynamic> json) {
    return ZenbasePresenceMember(
      key: (json['key'] ?? '').toString(),
      connectionId: (json['connection_id'] ?? '').toString(),
      user: json['user'] is Map
          ? Map<String, dynamic>.from(json['user'] as Map)
          : null,
      state: json['state'] is Map
          ? Map<String, dynamic>.from(json['state'] as Map)
          : const <String, dynamic>{},
      joinedAt: (json['joined_at'] ?? '').toString(),
    );
  }
}

/// Presence lifecycle event (`presence.sync`, `presence.join`, `presence.update`, `presence.leave`).
class ZenbaseRealtimePresenceEvent {
  final String type;
  final String channel;
  final List<ZenbasePresenceMember> members;
  final ZenbasePresenceMember? member;
  final String? timestamp;

  const ZenbaseRealtimePresenceEvent({
    required this.type,
    required this.channel,
    this.members = const [],
    this.member,
    this.timestamp,
  });

  factory ZenbaseRealtimePresenceEvent.fromJson(Map<String, dynamic> json) {
    final rawMembers =
        json['members'] is List ? json['members'] as List<dynamic> : const <dynamic>[];

    return ZenbaseRealtimePresenceEvent(
      type: (json['type'] ?? '').toString(),
      channel: (json['channel'] ?? '').toString(),
      members: rawMembers
          .whereType<Map<dynamic, dynamic>>()
          .map((m) => ZenbasePresenceMember.fromJson(Map<String, dynamic>.from(m)))
          .toList(),
      member: json['member'] is Map
          ? ZenbasePresenceMember.fromJson(
              Map<String, dynamic>.from(json['member'] as Map),
            )
          : null,
      timestamp: json['timestamp']?.toString(),
    );
  }
}
