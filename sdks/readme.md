# SDK JavaScript / TypeScript

## Ajouter le sous-dépôt

```bash
git remote add -f zenbase-sdk-js-ts <URL_DU_DEPOT>
git subtree add --prefix=sdks/js-ts zenbase-sdk-js-ts main --squash
```

## Récupérer les mises à jour

```bash
git subtree pull --prefix=sdks/js-ts zenbase-sdk-js-ts main --squash
```

## Envoyer les modifications

```bash
git subtree push --prefix=sdks/js-ts zenbase-sdk-js-ts main
```

## Publier sur le depot NPM

Genere la cle granilaire et mets la dans `.npmrc'

```
//registry.npmjs.org/:_authToken=npm_qPhJd...................
```

```bash
# Pour publier sur le depot NPM
npm publish --access public
```

```bash
# Pour verifier si tout est OK dans le package
dart pub publish --dry-run

# Pour publier sur pud.dev
dart pub publish
```
