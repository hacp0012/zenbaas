import 'dart:async';

/// Pluggable persistence interface for storing the authenticated user token.
///
/// By default, [InMemoryTokenStorage] is used so the SDK remains 100% Pure Dart.
/// In Flutter apps, implement this interface with `flutter_secure_storage` or
/// `shared_preferences` to persist user sessions across app restarts.
abstract class ZenbaseTokenStorage {
  /// Read the stored access token, or return `null` when no token is saved.
  FutureOr<String?> read();

  /// Persist the given access [token].
  FutureOr<void> write(String token);

  /// Remove any stored access token.
  FutureOr<void> delete();
}

/// Default in-memory implementation of [ZenbaseTokenStorage].
class InMemoryTokenStorage implements ZenbaseTokenStorage {
  String? _token;

  @override
  String? read() => _token;

  @override
  void write(String token) {
    _token = token;
  }

  @override
  void delete() {
    _token = null;
  }
}
