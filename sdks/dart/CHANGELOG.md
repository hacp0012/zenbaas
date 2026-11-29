## 0.1.0

- Initial release of the Pure Dart `zenbase_sdk` package (Flutter Mobile, Desktop, Web, and Dart Server/CLI).
- Added NoSQL Database module (`collection`, `from`, `where`, `whereEquals`, `whereIn`, `whereContains`, `orderBy`, `limit`, `offset`, `get`, `first`, `count`, `exists`, `paginate`, `find`, `create`, `update`, `replace`, `upsert`, `delete`, collection CRUD, optional validation schemas, and `ZenbaseBlob` binary helper).
- Added Authentication module (`signUp`, `signInWithPassword`, `signIn`, `sendOtp`, `verifyOtp`, `getUser`, `updatePassword`, `signOut`, `restoreSession`, `onAuthStateChange` broadcast `Stream`, and pluggable `ZenbaseTokenStorage`).
- Added Storage module (`uploadBytes`, `uploadText`, `list`, `getUsage`, `getPublicUrl`, `getDownloadUrl`, `download`, `delete`, `deleteMany`).
- Added Serverless PHP Web Functions module (`list`, `invoke`).
