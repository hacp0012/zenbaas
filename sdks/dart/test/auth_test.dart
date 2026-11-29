import 'dart:convert';

import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:test/test.dart';
import 'package:zenbase_sdk/zenbase_sdk.dart';

void main() {
  group('AuthModule', () {
    test(
        'handles signUp, getUser, updatePassword, signOut, token persistence, and auth stream',
        () async {
      final events = <ZenbaseAuthEvent>[];
      String? lastAuthHeader;
      String? lastUserTokenHeader;

      final mockClient = MockClient((request) async {
        lastAuthHeader = request.headers['Authorization'];
        lastUserTokenHeader = request.headers['X-Zenbase-User-Token'];

        if (request.url.path == '/api/v1/auth/signup') {
          return http.Response(
            jsonEncode({
              'data': {
                'user': {
                  'id': 'u-1',
                  'name': 'Alice Dev',
                  'email': 'alice@example.test',
                  'auth_method': 'password',
                  'is_blocked': false,
                },
                'token': 'zb_token_abc123',
              },
              'error': null,
            }),
            201,
          );
        }

        if (request.url.path == '/api/v1/auth/user') {
          return http.Response(
            jsonEncode({
              'data': {
                'user': {
                  'id': 'u-1',
                  'name': 'Alice Dev',
                  'email': 'alice@example.test',
                  'auth_method': 'password',
                  'is_blocked': false,
                },
              },
              'error': null,
            }),
            200,
          );
        }

        if (request.url.path == '/api/v1/auth/password') {
          return http.Response(
            jsonEncode({
              'data': {
                'updated': true,
                'user': {
                  'id': 'u-1',
                  'name': 'Alice Dev',
                  'email': 'alice@example.test',
                  'auth_method': 'password',
                  'is_blocked': false,
                },
              },
              'error': null,
            }),
            200,
          );
        }

        if (request.url.path == '/api/v1/auth/signout') {
          return http.Response(
            jsonEncode({
              'data': {'signed_out': true},
              'error': null,
            }),
            200,
          );
        }

        return http.Response(
            jsonEncode({'data': null, 'error': 'Unhandled'}), 500);
      });

      final storage = InMemoryTokenStorage();
      final zb = Zenbase(
        ZenbaseConfig(
          endpoint: 'https://api.zenbase.test',
          apiKey: 'zb_pub_app_key',
          httpClient: mockClient,
          tokenStorage: storage,
        ),
      );

      final sub = zb.auth.onAuthStateChange.listen((e) => events.add(e.event));

      final signUp = await zb.auth.signUp(
        name: 'Alice Dev',
        email: 'alice@example.test',
        password: 'password123',
      );
      expect(signUp.isAuthenticated, isTrue);
      expect(signUp.user?.email, equals('alice@example.test'));
      expect(storage.read(), equals('zb_token_abc123'));

      final me = await zb.auth.getUser();
      expect(me.requireData().id, equals('u-1'));
      expect(lastAuthHeader, equals('Bearer zb_token_abc123'));
      expect(lastUserTokenHeader, equals('zb_token_abc123'));

      final updatedPw = await zb.auth.updatePassword(
        currentPassword: 'password123',
        newPassword: 'newpassword456',
      );
      expect(updatedPw.isSuccess, isTrue);

      final signOut = await zb.auth.signOut();
      expect(signOut.requireData(), isTrue);
      expect(zb.auth.isAuthenticated, isFalse);
      expect(zb.auth.currentUser, isNull);
      expect(storage.read(), isNull);

      await Future<void>.delayed(Duration.zero);
      expect(
        events,
        equals([
          ZenbaseAuthEvent.signedUp,
          ZenbaseAuthEvent.userUpdated,
          ZenbaseAuthEvent.userUpdated,
          ZenbaseAuthEvent.signedOut,
        ]),
      );

      await sub.cancel();
      await zb.dispose();
    });

    test('handles OTP send & verify flow and restores persisted sessions',
        () async {
      final mockClient = MockClient((request) async {
        if (request.url.path == '/api/v1/auth/otp/send') {
          return http.Response(
            jsonEncode({
              'data': {
                'email': 'otp@example.test',
                'expires_at': '2026-11-29T10:50:00Z',
              },
              'error': null,
            }),
            200,
          );
        }

        if (request.url.path == '/api/v1/auth/otp/verify') {
          return http.Response(
            jsonEncode({
              'data': {
                'user': {
                  'id': 'u-otp',
                  'email': 'otp@example.test',
                  'auth_method': 'otp',
                  'is_blocked': false,
                },
                'token': 'zb_token_otp_999',
              },
              'error': null,
            }),
            200,
          );
        }

        if (request.url.path == '/api/v1/auth/user') {
          if (request.headers['X-Zenbase-User-Token'] == 'zb_token_expired') {
            return http.Response(
              jsonEncode(
                  {'data': null, 'error': 'Utilisateur non authentifié.'}),
              401,
            );
          }

          return http.Response(
            jsonEncode({
              'data': {
                'user': {
                  'id': 'u-otp',
                  'email': 'otp@example.test',
                  'auth_method': 'otp',
                  'is_blocked': false,
                },
              },
              'error': null,
            }),
            200,
          );
        }

        return http.Response(
            jsonEncode({'data': null, 'error': 'Unhandled'}), 500);
      });

      final storage = InMemoryTokenStorage();
      final zb = Zenbase(
        ZenbaseConfig(
          endpoint: 'https://api.zenbase.test',
          apiKey: 'zb_pub_key',
          httpClient: mockClient,
          tokenStorage: storage,
        ),
      );

      final otpDispatch = await zb.auth.sendOtp('otp@example.test');
      expect(otpDispatch.isSuccess, isTrue);
      expect(otpDispatch.email, equals('otp@example.test'));

      final verified = await zb.auth.verifyOtp(
        email: 'otp@example.test',
        code: '123456',
      );
      expect(verified.isAuthenticated, isTrue);
      expect(storage.read(), equals('zb_token_otp_999'));

      // Restore valid token in a fresh client instance sharing storage
      final zbRestored = Zenbase(
        ZenbaseConfig(
          endpoint: 'https://api.zenbase.test',
          apiKey: 'zb_pub_key',
          httpClient: mockClient,
          tokenStorage: storage,
        ),
      );

      final restoredSession = await zbRestored.auth.restoreSession();
      expect(restoredSession.isAuthenticated, isTrue);
      expect(restoredSession.user?.id, equals('u-otp'));

      // Expired token gets cleared automatically on HTTP 401
      storage.write('zb_token_expired');
      final failedRestore = await zbRestored.auth.restoreSession();
      expect(failedRestore.hasError, isTrue);
      expect(storage.read(), isNull);
      expect(zbRestored.auth.isAuthenticated, isFalse);

      await zb.dispose();
      await zbRestored.dispose();
    });
  });
}
