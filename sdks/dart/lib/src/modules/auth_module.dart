import 'dart:async';

import '../core/http_client.dart';
import '../core/token_storage.dart';
import '../core/zenbase_response.dart';
import '../models/auth_models.dart';

/// Module for managing end-user authentication (`auth_users`) on Zenbase.
class AuthModule {
  final ZenbaseHttpClient _http;
  final ZenbaseTokenStorage _tokenStorage;
  final StreamController<ZenbaseAuthStateChange> _controller =
      StreamController<ZenbaseAuthStateChange>.broadcast();

  ZenbaseUser? _currentUser;

  /// Creates an [AuthModule].
  AuthModule(this._http, {ZenbaseTokenStorage? tokenStorage})
      : _tokenStorage = tokenStorage ?? InMemoryTokenStorage();

  /// Broadcast stream emitting every authentication lifecycle transition.
  ///
  /// Ideal for Flutter `StreamBuilder`, Riverpod `StreamProvider`, or Bloc.
  Stream<ZenbaseAuthStateChange> get onAuthStateChange => _controller.stream;

  /// Whether a tenant user Bearer token is currently active in memory.
  bool get isAuthenticated => _http.userToken != null;

  /// Currently active tenant user Bearer token, or `null` when signed out.
  String? get token => _http.userToken;

  /// Last fetched or authenticated [ZenbaseUser] cached in memory.
  ZenbaseUser? get currentUser => _currentUser;

  /// Registers a new user with [email], [password], and optional display [name].
  Future<ZenbaseAuthSession> signUp({
    required String email,
    required String password,
    String? name,
  }) async {
    final response = await _http.request<Map<String, dynamic>>(
      'POST',
      '/auth/signup',
      body: {
        'email': email,
        'password': password,
        if (name != null && name.trim().isNotEmpty) 'name': name.trim(),
      },
      parser: (raw) => Map<String, dynamic>.from(raw as Map),
    );

    return _handleAuthResponse(response, ZenbaseAuthEvent.signedUp);
  }

  /// Signs in an existing user with [email] and [password].
  Future<ZenbaseAuthSession> signInWithPassword({
    required String email,
    required String password,
  }) async {
    final response = await _http.request<Map<String, dynamic>>(
      'POST',
      '/auth/signin',
      body: {
        'email': email,
        'password': password,
      },
      parser: (raw) => Map<String, dynamic>.from(raw as Map),
    );

    return _handleAuthResponse(response, ZenbaseAuthEvent.signedIn);
  }

  /// Shorthand alias for [signInWithPassword].
  Future<ZenbaseAuthSession> signIn({
    required String email,
    required String password,
  }) {
    return signInWithPassword(email: email, password: password);
  }

  /// Generates and dispatches a 6-digit OTP code by email (valid for 10 minutes).
  Future<ZenbaseOtpDispatchResult> sendOtp(String email) async {
    final response = await _http.request<Map<String, dynamic>>(
      'POST',
      '/auth/otp/send',
      body: {'email': email},
      parser: (raw) => Map<String, dynamic>.from(raw as Map),
    );

    if (response.hasError) {
      return ZenbaseOtpDispatchResult(
        error: response.error,
        statusCode: response.statusCode,
      );
    }

    final data = response.data ?? const <String, dynamic>{};
    return ZenbaseOtpDispatchResult(
      email: data['email'] as String?,
      expiresAt: data['expires_at'] as String?,
      statusCode: response.statusCode,
    );
  }

  /// Verifies a 6-digit OTP [code] for [email] and opens an authenticated session.
  Future<ZenbaseAuthSession> verifyOtp({
    required String email,
    required String code,
  }) async {
    final response = await _http.request<Map<String, dynamic>>(
      'POST',
      '/auth/otp/verify',
      body: {
        'email': email,
        'code': code,
      },
      parser: (raw) => Map<String, dynamic>.from(raw as Map),
    );

    return _handleAuthResponse(response, ZenbaseAuthEvent.signedIn);
  }

  /// Fetches the currently authenticated user profile from `/api/v1/auth/user`.
  Future<ZenbaseResponse<ZenbaseUser>> getUser() async {
    final response = await _http.request<ZenbaseUser>(
      'GET',
      '/auth/user',
      parser: (raw) {
        final map = Map<String, dynamic>.from(raw as Map);
        final userJson = map['user'] is Map
            ? Map<String, dynamic>.from(map['user'] as Map)
            : map;
        return ZenbaseUser.fromJson(userJson);
      },
    );

    if (response.isSuccess && response.data != null) {
      _currentUser = response.data;
      _emit(ZenbaseAuthEvent.userUpdated);
    }

    return response;
  }

  /// Updates the authenticated user's password.
  Future<ZenbaseResponse<ZenbaseUser>> updatePassword({
    String? currentPassword,
    required String newPassword,
  }) async {
    final response = await _http.request<ZenbaseUser>(
      'PUT',
      '/auth/password',
      body: {
        'current_password': currentPassword,
        'new_password': newPassword,
      },
      parser: (raw) {
        final map = Map<String, dynamic>.from(raw as Map);
        final userJson = map['user'] is Map
            ? Map<String, dynamic>.from(map['user'] as Map)
            : map;
        return ZenbaseUser.fromJson(userJson);
      },
    );

    if (response.isSuccess && response.data != null) {
      _currentUser = response.data;
      _emit(ZenbaseAuthEvent.userUpdated);
    }

    return response;
  }

  /// Sends a password reset email containing a 6-digit code and (optionally)
  /// a clickable reset link when [redirectUrl] is provided.
  Future<ZenbaseForgotPasswordResult> forgotPassword(
    String email, {
    String? redirectUrl,
  }) async {
    final response = await _http.request<Map<String, dynamic>>(
      'POST',
      '/auth/forgot-password',
      body: {
        'email': email,
        if (redirectUrl != null && redirectUrl.trim().isNotEmpty)
          'redirect_url': redirectUrl.trim(),
      },
      parser: (raw) => Map<String, dynamic>.from(raw as Map),
    );

    if (response.hasError) {
      return ZenbaseForgotPasswordResult(
        sent: false,
        error: response.error,
        statusCode: response.statusCode,
      );
    }

    final data = response.data ?? const <String, dynamic>{};
    return ZenbaseForgotPasswordResult(
      sent: data['sent'] == true,
      expiresInMinutes: (data['expires_in_minutes'] as num?)?.toInt(),
      statusCode: response.statusCode,
    );
  }

  /// Verifies whether a 6-digit [code] (with [email]) or a reset link [token]
  /// is currently valid without consuming it.
  Future<ZenbaseVerifyPasswordResetResult> verifyPasswordReset({
    String? email,
    String? code,
    String? token,
  }) async {
    final response = await _http.request<Map<String, dynamic>>(
      'POST',
      '/auth/reset-password/verify',
      body: {
        if (email != null && email.trim().isNotEmpty) 'email': email.trim(),
        if (code != null && code.trim().isNotEmpty) 'code': code.trim(),
        if (token != null && token.trim().isNotEmpty) 'token': token.trim(),
      },
      parser: (raw) => Map<String, dynamic>.from(raw as Map),
    );

    if (response.hasError) {
      return ZenbaseVerifyPasswordResetResult(
        valid: false,
        error: response.error,
        statusCode: response.statusCode,
      );
    }

    final data = response.data ?? const <String, dynamic>{};
    return ZenbaseVerifyPasswordResetResult(
      valid: data['valid'] == true,
      email: data['email'] as String?,
      expiresAt: data['expires_at'] as String?,
      statusCode: response.statusCode,
    );
  }

  /// Resets the user's password using either [email] + 6-digit [code] or a
  /// reset link [token]. When [signIn] is `true` (default), opens and persists
  /// a fresh authenticated session automatically.
  Future<ZenbaseResetPasswordResult> resetPassword({
    String? email,
    String? code,
    String? token,
    required String newPassword,
    bool signIn = true,
  }) async {
    final response = await _http.request<Map<String, dynamic>>(
      'POST',
      '/auth/reset-password',
      body: {
        if (email != null && email.trim().isNotEmpty) 'email': email.trim(),
        if (code != null && code.trim().isNotEmpty) 'code': code.trim(),
        if (token != null && token.trim().isNotEmpty) 'token': token.trim(),
        'new_password': newPassword,
        'sign_in': signIn,
      },
      parser: (raw) => Map<String, dynamic>.from(raw as Map),
    );

    if (response.hasError) {
      return ZenbaseResetPasswordResult(
        reset: false,
        error: response.error,
        statusCode: response.statusCode,
      );
    }

    final data = response.data ?? const <String, dynamic>{};
    final resetOk = data['reset'] == true;
    final user = data['user'] is Map
        ? ZenbaseUser.fromJson(Map<String, dynamic>.from(data['user'] as Map))
        : null;
    final freshToken = data['token'] as String?;

    if (resetOk) {
      if (freshToken != null && freshToken.isNotEmpty) {
        _http.userToken = freshToken;
        await _tokenStorage.write(freshToken);
        _currentUser = user;
        _emit(ZenbaseAuthEvent.signedIn);
      } else {
        _http.userToken = null;
        await _tokenStorage.delete();
        _currentUser = null;
        _emit(ZenbaseAuthEvent.signedOut);
      }
    }

    return ZenbaseResetPasswordResult(
      reset: resetOk,
      user: user,
      token: freshToken,
      statusCode: response.statusCode,
    );
  }

  /// Revokes the active session token on the server and clears local state & storage.
  Future<ZenbaseResponse<bool>> signOut() async {
    final response = await _http.request<bool>(
      'POST',
      '/auth/signout',
      parser: (raw) => raw is Map && raw['signed_out'] == true,
    );

    _http.userToken = null;
    _currentUser = null;
    await _tokenStorage.delete();
    _emit(ZenbaseAuthEvent.signedOut);

    return response;
  }

  /// Clears the local session and persisted token without making a network request.
  Future<void> clearSession() async {
    _http.userToken = null;
    _currentUser = null;
    await _tokenStorage.delete();
    _emit(ZenbaseAuthEvent.signedOut);
  }

  /// Manually sets (or clears when `null`) the active Bearer token and persists it.
  Future<void> setToken(String? token) async {
    _http.userToken = token;
    if (_http.userToken == null) {
      _currentUser = null;
      await _tokenStorage.delete();
    } else {
      await _tokenStorage.write(_http.userToken!);
    }
    _emit(ZenbaseAuthEvent.tokenChanged);
  }

  /// Restores a previously persisted token from [ZenbaseTokenStorage].
  ///
  /// When [fetchUser] is `true` (default), also calls [getUser] to validate
  /// the token and populate [currentUser]. If the token is rejected (HTTP 401),
  /// the stale session is cleared automatically.
  Future<ZenbaseAuthSession> restoreSession({bool fetchUser = true}) async {
    final storedToken = await _tokenStorage.read();
    if (storedToken == null || storedToken.trim().isEmpty) {
      return const ZenbaseAuthSession();
    }

    _http.userToken = storedToken;
    _emit(ZenbaseAuthEvent.tokenChanged);

    if (!fetchUser) {
      return ZenbaseAuthSession(user: _currentUser, token: _http.userToken);
    }

    final userResponse = await getUser();
    if (userResponse.hasError) {
      if (userResponse.statusCode == 401) {
        await clearSession();
      }
      return ZenbaseAuthSession(
        error: userResponse.error,
        statusCode: userResponse.statusCode,
      );
    }

    return ZenbaseAuthSession(
      user: userResponse.data,
      token: _http.userToken,
      statusCode: userResponse.statusCode,
    );
  }

  /// Closes the internal [onAuthStateChange] stream controller.
  Future<void> dispose() async {
    if (!_controller.isClosed) {
      await _controller.close();
    }
  }

  Future<ZenbaseAuthSession> _handleAuthResponse(
    ZenbaseResponse<Map<String, dynamic>> response,
    ZenbaseAuthEvent event,
  ) async {
    if (response.hasError || response.data == null) {
      return ZenbaseAuthSession(
        error: response.error ?? 'Échec de l\'authentification.',
        statusCode: response.statusCode,
      );
    }

    final payload = response.data!;
    final rawToken = payload['token'] as String?;
    final rawUser = payload['user'];
    final parsedUser = rawUser is Map
        ? ZenbaseUser.fromJson(Map<String, dynamic>.from(rawUser))
        : null;

    if (rawToken != null && rawToken.isNotEmpty) {
      _http.userToken = rawToken;
      _currentUser = parsedUser;
      await _tokenStorage.write(rawToken);
      _emit(event);
    }

    return ZenbaseAuthSession(
      user: parsedUser,
      token: rawToken,
      statusCode: response.statusCode,
    );
  }

  void _emit(ZenbaseAuthEvent event) {
    if (!_controller.isClosed) {
      _controller.add(
        ZenbaseAuthStateChange(
          event: event,
          user: _currentUser,
          token: _http.userToken,
        ),
      );
    }
  }
}
