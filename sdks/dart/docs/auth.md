# Authentification — `zenbase_sdk`

Le module `zb.auth` gère les utilisateurs finaux stockés dans la table `auth_users` de la base SQLite de votre application.

## Email & Mot de passe

```dart
// Inscription
final signUp = await zb.auth.signUp(
  name: 'Alex Dev',
  email: 'alex@example.com',
  password: 'Password123!',
);

// Connexion
final signIn = await zb.auth.signInWithPassword(
  email: 'alex@example.com',
  password: 'Password123!',
);

// Profil courant & changement de mot de passe
final me = await zb.auth.getUser();
await zb.auth.updatePassword(
  currentPassword: 'Password123!',
  newPassword: 'NewPassword456!',
);

// Déconnexion
await zb.auth.signOut();
```

## Connexion sans mot de passe par code OTP (6 chiffres)

```dart
// 1. Envoyer le code OTP par e-mail (valable 10 minutes)
final sent = await zb.auth.sendOtp('alex@example.com');

// 2. Vérifier le code saisi par l'utilisateur
final session = await zb.auth.verifyOtp(
  email: 'alex@example.com',
  code: '482910',
);
```

## Mot de passe oublié & réinitialisation (`forgotPassword` / `resetPassword`)

Offrez à vos utilisateurs Flutter une récupération de mot de passe native par **code à 6 chiffres** (ou via lien `redirectUrl` sur Web / Deep Link) :

```dart
// 1. Demander l'envoi du code de réinitialisation (valable 15 minutes)
final forgot = await zb.auth.forgotPassword(
  'alex@example.com',
  // Optionnel (Web / Deep Link) : redirectUrl: 'https://mon-app.com/reset-password',
);

// 2. (Optionnel) Vérifier le code avant d'afficher l'écran "Nouveau mot de passe"
final check = await zb.auth.verifyPasswordReset(
  email: 'alex@example.com',
  code: '482910',
);

// 3. Réinitialiser le mot de passe et ouvrir automatiquement une nouvelle session
final result = await zb.auth.resetPassword(
  email: 'alex@example.com',
  code: '482910',
  newPassword: 'NewStrongPassword456!',
  signIn: true, // défaut : true
);

if (result.isAuthenticated) {
  print('Mot de passe réinitialisé pour ${result.user?.email}');
}
```

> **Alternative via OTP :** un utilisateur qui vient de se connecter via `zb.auth.verifyOtp(...)` dispose d'une fenêtre de **10 minutes** pour appeler `zb.auth.updatePassword(newPassword: '...')` sans fournir `currentPassword`.

## Écoute réactive dans Flutter (`StreamBuilder`)

`zb.auth.onAuthStateChange` expose un `Stream<ZenbaseAuthStateChange>` broadcast directement exploitable dans Flutter :

```dart
StreamBuilder<ZenbaseAuthStateChange>(
  stream: zb.auth.onAuthStateChange,
  builder: (context, snapshot) {
    final user = snapshot.data?.user ?? zb.auth.currentUser;
    if (user == null) {
      return const LoginScreen();
    }
    return HomeScreen(user: user);
  },
);
```

## Persistance de session dans Flutter (`ZenbaseTokenStorage`)

Pour rester **100 % Pure Dart** (et compatible Web, Desktop, Mobile & CLI), le SDK stocke le jeton en mémoire par défaut. Pour le persister sur l'appareil (ex. avec `flutter_secure_storage`), implémentez `ZenbaseTokenStorage` en quelques lignes :

```dart
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:zenbase_sdk/zenbase_sdk.dart';

class SecureTokenStorage implements ZenbaseTokenStorage {
  final _storage = const FlutterSecureStorage();
  static const _key = 'zenbase_access_token';

  @override
  Future<String?> read() => _storage.read(key: _key);

  @override
  Future<void> write(String token) => _storage.write(key: _key, value: token);

  @override
  Future<void> delete() => _storage.delete(key: _key);
}

// Au démarrage de l'application :
final zb = Zenbase(
  ZenbaseConfig(
    endpoint: 'https://api.votre-domaine.com',
    apiKey: 'zb_pub_...',
    tokenStorage: SecureTokenStorage(),
  ),
);

await zb.auth.restoreSession();
```
