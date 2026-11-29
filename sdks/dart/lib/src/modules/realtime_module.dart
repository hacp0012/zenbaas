import 'dart:async';
import 'dart:convert';
import 'dart:math';

import 'package:http/http.dart' as http;
import 'package:web_socket_channel/web_socket_channel.dart';

import '../core/http_client.dart';
import '../core/zenbase_response.dart';
import '../models/database_models.dart';
import '../models/realtime_models.dart';

/// Handle returned by `collection(...).subscribe()` or `realtime.subscribeCollection(...)`.
class ZenbaseRealtimeSubscription {
  final Stream<ZenbaseRealtimeDbEvent> stream;
  final Future<void> Function() _cancel;

  ZenbaseRealtimeSubscription({
    required this.stream,
    required Future<void> Function() onCancel,
  }) : _cancel = onCancel;

  /// Unsubscribes and releases underlying stream resources.
  Future<void> cancel() => _cancel();
}

/// Multiplexed channel handle for `db:<collection>`, `presence:<room>`, or `broadcast:<room>`.
class ZenbaseRealtimeChannel {
  final RealtimeModule _module;
  final String name;

  final StreamController<ZenbaseRealtimeDbEvent> _dbController =
      StreamController<ZenbaseRealtimeDbEvent>.broadcast();
  final StreamController<ZenbaseRealtimeBroadcastEvent> _broadcastController =
      StreamController<ZenbaseRealtimeBroadcastEvent>.broadcast();
  final StreamController<ZenbaseRealtimePresenceEvent> _presenceController =
      StreamController<ZenbaseRealtimePresenceEvent>.broadcast();
  final StreamController<Map<String, dynamic>> _pushController =
      StreamController<Map<String, dynamic>>.broadcast();

  String? _recordId;
  List<ZenbaseQueryFilter> _filters = const [];
  Map<String, dynamic>? _state;
  bool _subscribed = false;

  ZenbaseRealtimeChannel(this._module, this.name);

  /// Stream of DB mutation events on this channel.
  Stream<ZenbaseRealtimeDbEvent> get dbStream => _dbController.stream;

  /// Stream of Broadcast events on this channel.
  Stream<ZenbaseRealtimeBroadcastEvent> get broadcastStream =>
      _broadcastController.stream;

  /// Stream of Presence events on this channel.
  Stream<ZenbaseRealtimePresenceEvent> get presenceStream =>
      _presenceController.stream;

  /// Stream of raw sovereign Push payloads on a `push:<device_token>` channel.
  Stream<Map<String, dynamic>> get pushStream => _pushController.stream;

  /// Subscribes to this channel over the shared WebSocket connection.
  Future<ZenbaseRealtimeChannel> subscribe({
    String? recordId,
    List<ZenbaseQueryFilter> filters = const [],
    Map<String, dynamic>? state,
  }) async {
    _recordId = recordId;
    _filters = filters;
    _state = state;
    _subscribed = true;
    await _module._subscribeChannel(this);
    return this;
  }

  /// Unsubscribes from this channel.
  void unsubscribe() {
    if (!_subscribed) {
      return;
    }
    _subscribed = false;
    _module._unsubscribeChannel(name);
  }

  /// Updates this client's Presence state in a `presence:<room>` channel.
  void track(Map<String, dynamic> state) {
    _state = state;
    _module._sendJson({
      'type': 'presence.track',
      'channel': name,
      'state': state,
    });
  }

  /// Removes this client from the Presence room without disconnecting.
  void untrack() {
    _module._sendJson({
      'type': 'presence.untrack',
      'channel': name,
    });
  }

  /// Sends an ephemeral Broadcast event to other subscribers in `broadcast:<room>`.
  void send(
    String event,
    Map<String, dynamic> payload, {
    bool self = false,
  }) {
    _module._sendJson({
      'type': 'broadcast',
      'channel': name,
      'event': event,
      'payload': payload,
      'self': self,
    });
  }

  Map<String, dynamic> _toSubscribeMessage() {
    return {
      'type': 'subscribe',
      'channel': name,
      if (_recordId != null) 'record_id': _recordId,
      if (_filters.isNotEmpty)
        'filters': _filters.map((f) => f.toJson()).toList(),
      if (_state != null) 'state': _state,
    };
  }

  void _dispatchDb(ZenbaseRealtimeDbEvent event) {
    if (!_dbController.isClosed) {
      _dbController.add(event);
    }
  }

  void _dispatchBroadcast(ZenbaseRealtimeBroadcastEvent event) {
    if (!_broadcastController.isClosed) {
      _broadcastController.add(event);
    }
  }

  void _dispatchPresence(ZenbaseRealtimePresenceEvent event) {
    if (!_presenceController.isClosed) {
      _presenceController.add(event);
    }
  }

  void _dispatchPush(Map<String, dynamic> event) {
    if (!_pushController.isClosed) {
      _pushController.add(event);
    }
  }

  Future<void> _dispose() async {
    await _dbController.close();
    await _broadcastController.close();
    await _presenceController.close();
    await _pushController.close();
  }
}

/// Real-time WebSocket & SSE client for Zenbase (DB Realtime, Presence, Broadcast).
class RealtimeModule {
  final ZenbaseHttpClient _http;
  final Map<String, ZenbaseRealtimeChannel> _channels = {};
  final StreamController<ZenbaseRealtimeStatus> _statusController =
      StreamController<ZenbaseRealtimeStatus>.broadcast();

  WebSocketChannel? _wsChannel;
  StreamSubscription<dynamic>? _wsSubscription;
  ZenbaseRealtimeStatus _status = ZenbaseRealtimeStatus.disconnected;
  Future<void>? _connectingFuture;
  Timer? _reconnectTimer;
  int _reconnectAttempts = 0;
  bool _manualDisconnect = false;
  String? _activePushToken;

  /// Creates a [RealtimeModule].
  RealtimeModule(this._http);

  /// Associates a registered Push device token (`zb_push_...`) with future Realtime tickets.
  void setPushToken(String? token) {
    _activePushToken = token;
  }

  /// Current connection status.
  ZenbaseRealtimeStatus get status => _status;

  /// Broadcast stream emitting status changes.
  Stream<ZenbaseRealtimeStatus> get statusStream => _statusController.stream;

  /// Requests a short-lived signed HMAC ticket from Laravel (`POST /api/v1/realtime/token`).
  Future<ZenbaseResponse<ZenbaseRealtimeToken>> requestToken({String? pushToken}) {
    final effectivePushToken = pushToken ?? _activePushToken;
    return _http.request<ZenbaseRealtimeToken>(
      'POST',
      '/realtime/token',
      body: effectivePushToken != null ? {'push_token': effectivePushToken} : null,
      parser: (raw) => ZenbaseRealtimeToken.fromJson(
        Map<String, dynamic>.from(raw as Map),
      ),
    );
  }

  /// Opens (or reuses) the multiplexed WebSocket connection.
  Future<void> connect() async {
    if (_wsChannel != null && _status == ZenbaseRealtimeStatus.connected) {
      return;
    }
    if (_connectingFuture != null) {
      return _connectingFuture;
    }

    _manualDisconnect = false;
    _setStatus(
      _reconnectAttempts > 0
          ? ZenbaseRealtimeStatus.reconnecting
          : ZenbaseRealtimeStatus.connecting,
    );

    _connectingFuture = _doConnect().whenComplete(() {
      _connectingFuture = null;
    });

    return _connectingFuture;
  }

  Future<void> _doConnect() async {
    final tokenRes = await requestToken();
    if (tokenRes.hasError || tokenRes.data == null) {
      _setStatus(ZenbaseRealtimeStatus.error);
      throw StateError(
        tokenRes.error ?? 'Unable to obtain a Zenbase Realtime token.',
      );
    }

    final ticket = tokenRes.data!;
    final uri = Uri.parse(ticket.wsUrl).replace(
      queryParameters: {'token': ticket.token},
    );

    final ws = WebSocketChannel.connect(uri);
    await ws.ready;

    _wsChannel = ws;
    _reconnectAttempts = 0;
    _setStatus(ZenbaseRealtimeStatus.connected);

    _wsSubscription = ws.stream.listen(
      (raw) => _handleIncomingMessage(raw.toString()),
      onError: (_) {
        _setStatus(ZenbaseRealtimeStatus.error);
        _scheduleReconnect();
      },
      onDone: () {
        _wsChannel = null;
        if (!_manualDisconnect) {
          _scheduleReconnect();
        } else {
          _setStatus(ZenbaseRealtimeStatus.disconnected);
        }
      },
      cancelOnError: false,
    );

    for (final channel in _channels.values) {
      if (channel._subscribed) {
        _sendJson(channel._toSubscribeMessage());
      }
    }
  }

  /// Returns an existing or newly created [ZenbaseRealtimeChannel].
  ZenbaseRealtimeChannel channel(String name) {
    final clean = name.trim();
    return _channels.putIfAbsent(
      clean,
      () => ZenbaseRealtimeChannel(this, clean),
    );
  }

  /// Subscribes to DB mutation events on [collection] via WebSocket (default) or SSE.
  Future<ZenbaseRealtimeSubscription> subscribeCollection(
    String collection, {
    String? recordId,
    List<ZenbaseQueryFilter> filters = const [],
    List<String>? events,
    bool useSse = false,
  }) async {
    final channelName =
        recordId != null && recordId.isNotEmpty ? 'db:$collection:$recordId' : 'db:$collection';

    if (useSse) {
      return subscribeSse([channelName], filters: filters, events: events);
    }

    final ch = channel(channelName);
    await ch.subscribe(recordId: recordId, filters: filters);

    final filteredStream = events == null || events.isEmpty
        ? ch.dbStream
        : ch.dbStream.where((e) => events.contains(e.event));

    return ZenbaseRealtimeSubscription(
      stream: filteredStream,
      onCancel: () async {
        ch.unsubscribe();
      },
    );
  }

  /// Opens a read-only Server-Sent Events (SSE) stream for `db:*` or `broadcast:*` channels.
  Future<ZenbaseRealtimeSubscription> subscribeSse(
    List<String> channels, {
    List<ZenbaseQueryFilter> filters = const [],
    List<String>? events,
  }) async {
    final tokenRes = await requestToken();
    if (tokenRes.hasError || tokenRes.data == null) {
      throw StateError(
        tokenRes.error ?? 'Unable to obtain a Zenbase Realtime SSE token.',
      );
    }

    final query = <String, String>{
      'token': tokenRes.data!.token,
      'channels': channels.join(','),
      if (filters.isNotEmpty)
        'filters': jsonEncode(filters.map((f) => f.toJson()).toList()),
    };

    final uri = Uri.parse(tokenRes.data!.sseUrl).replace(queryParameters: query);
    final client = http.Client();
    final request = http.Request('GET', uri)
      ..headers['Accept'] = 'text/event-stream';

    final response = await client.send(request);
    if (response.statusCode < 200 || response.statusCode >= 300) {
      client.close();
      throw StateError('SSE connection failed with HTTP ${response.statusCode}.');
    }

    final controller = StreamController<ZenbaseRealtimeDbEvent>.broadcast();
    var buffer = '';

    final sub = response.stream.transform(utf8.decoder).listen(
      (chunk) {
        buffer += chunk;
        final blocks = buffer.split('\n\n');
        buffer = blocks.removeLast();

        for (final block in blocks) {
          final dataLine = block
              .split('\n')
              .firstWhere((line) => line.startsWith('data:'), orElse: () => '');
          if (dataLine.isEmpty) {
            continue;
          }
          try {
            final parsed = jsonDecode(dataLine.substring(5).trim());
            if (parsed is Map && parsed['type'] == 'db') {
              final event = ZenbaseRealtimeDbEvent.fromJson(
                Map<String, dynamic>.from(parsed),
              );
              if (events == null || events.isEmpty || events.contains(event.event)) {
                controller.add(event);
              }
            }
          } catch (_) {
            // Ignore malformed SSE chunks
          }
        }
      },
      onError: (Object err) {
        if (!controller.isClosed) {
          controller.addError(err);
        }
      },
      onDone: () {
        if (!controller.isClosed) {
          controller.close();
        }
      },
    );

    return ZenbaseRealtimeSubscription(
      stream: controller.stream,
      onCancel: () async {
        await sub.cancel();
        client.close();
        await controller.close();
      },
    );
  }

  /// Publishes a Broadcast event via Laravel's REST endpoint (`POST /api/v1/realtime/broadcast`).
  Future<ZenbaseResponse<bool>> broadcast(
    String channel,
    String event, {
    Map<String, dynamic> payload = const {},
  }) {
    return _http.request<bool>(
      'POST',
      '/realtime/broadcast',
      body: {
        'channel': channel,
        'event': event,
        'payload': payload,
      },
      parser: (raw) => raw is Map && raw['published'] == true,
    );
  }

  /// Disconnects the WebSocket connection and cancels automatic retries.
  Future<void> disconnect() async {
    _manualDisconnect = true;
    _reconnectTimer?.cancel();
    _reconnectTimer = null;
    await _wsSubscription?.cancel();
    _wsSubscription = null;
    await _wsChannel?.sink.close();
    _wsChannel = null;
    _setStatus(ZenbaseRealtimeStatus.disconnected);
  }

  /// Releases all channels and stream controllers.
  Future<void> dispose() async {
    await disconnect();
    for (final ch in _channels.values) {
      await ch._dispose();
    }
    _channels.clear();
    await _statusController.close();
  }

  Future<void> _subscribeChannel(ZenbaseRealtimeChannel channel) async {
    _channels[channel.name] = channel;
    await connect();
    _sendJson(channel._toSubscribeMessage());
  }

  void _unsubscribeChannel(String name) {
    _channels.remove(name);
    if (_wsChannel != null && _status == ZenbaseRealtimeStatus.connected) {
      _sendJson({'type': 'unsubscribe', 'channel': name});
    }
  }

  void _sendJson(Map<String, dynamic> message) {
    final ws = _wsChannel;
    if (ws != null && _status == ZenbaseRealtimeStatus.connected) {
      ws.sink.add(jsonEncode(message));
    }
  }

  void _handleIncomingMessage(String raw) {
    dynamic decoded;
    try {
      decoded = jsonDecode(raw);
    } catch (_) {
      return;
    }
    if (decoded is! Map) {
      return;
    }

    final map = Map<String, dynamic>.from(decoded);
    final channelName = map['channel']?.toString();
    if (channelName == null) {
      return;
    }

    final ch = _channels[channelName];
    if (ch == null) {
      return;
    }

    final type = (map['type'] ?? '').toString();
    if (type == 'db') {
      ch._dispatchDb(ZenbaseRealtimeDbEvent.fromJson(map));
    } else if (type == 'broadcast') {
      ch._dispatchBroadcast(ZenbaseRealtimeBroadcastEvent.fromJson(map));
    } else if (type == 'push') {
      ch._dispatchPush(map);
    } else if (type.startsWith('presence.')) {
      ch._dispatchPresence(ZenbaseRealtimePresenceEvent.fromJson(map));
    }
  }

  void _scheduleReconnect() {
    if (_manualDisconnect || _channels.isEmpty) {
      _setStatus(ZenbaseRealtimeStatus.disconnected);
      return;
    }
    _reconnectAttempts++;
    _setStatus(ZenbaseRealtimeStatus.reconnecting);
    final delaySeconds = min(30, pow(2, min(_reconnectAttempts - 1, 5)).toInt());
    _reconnectTimer?.cancel();
    _reconnectTimer = Timer(Duration(seconds: delaySeconds), () {
      connect().catchError((_) {
        _scheduleReconnect();
      });
    });
  }

  void _setStatus(ZenbaseRealtimeStatus next) {
    if (_status == next) {
      return;
    }
    _status = next;
    if (!_statusController.isClosed) {
      _statusController.add(next);
    }
  }
}
