# Suivi des tickets

Application Symfony de gestion de tickets.

## Démarrer

```bash
composer install
php bin/console doctrine:migrations:migrate
symfony serve -d
```

## Rappels d'échéance

La commande `app:tickets:remind-deadlines` envoie un seul e-mail récapitulatif
par destinataire les jours de rappel (J-1, J+1, puis chaque semaine). Elle est
planifiée par `src/Schedule.php` tous les jours à 8 h (Europe/Paris).

Le scheduler Symfony ne s'exécute pas tout seul : un worker Messenger doit
consommer la file `scheduler_default`.

```bash
php bin/console messenger:consume scheduler_default --time-limit=3600
```

En production, lancer ce worker en service (systemd, Supervisor…) et le
redémarrer à chaque déploiement. Sans ce worker, aucun rappel n'est envoyé.

Les comparaisons de dates se font sur la date calendaire via
`App\Service\DeadlineCalendar`, indépendamment du fuseau horaire dans lequel
les objets `DateTimeImmutable` ont été créés.

## Étiquettes

Le vocabulaire est partagé et géré par les administrateurs sur `/admin/tags`
(nom + couleur). Les autres utilisateurs se contentent de cocher les étiquettes
existantes sur un ticket, sans pouvoir en créer.

La liste et le Kanban se filtrent par étiquette (`?tag=<id>`), et l'export CSV
ajoute une colonne « Étiquettes ». Supprimer une étiquette la retire des tickets
qui la portaient, sans supprimer les tickets.

## Tests

```bash
php bin/phpunit
```

Les tests utilisent la base `ticket_test` (suffixe automatique du `when@test`
de `config/packages/doctrine.yaml`). Créer la base et appliquer les migrations
avant la première exécution :

```bash
php bin/console doctrine:database:create --if-not-exists --env=test
php bin/console doctrine:migrations:migrate --no-interaction --env=test
```

Si votre base locale diffère des valeurs par défaut de `.env` (MySQL en `root`
sans mot de passe), créez un fichier `.env.test.local` — non versionné — pour
surcharger `DATABASE_URL` sans modifier `.env` :

```bash
DATABASE_URL="mysql://app:motdepasse@127.0.0.1:3306/ticket?serverVersion=8.0.30&charset=utf8mb4"
```

Le suffixe `_test` reste ajouté automatiquement par `when@test`.

## Contrôles qualité

Tous les contrôles s'exécutent avec une seule commande :

```bash
composer ci
```

Elle enchaîne, dans cet ordre :

1. `php-cs-fixer fix --dry-run --diff` (style Symfony) ;
2. `rector process --dry-run` (montée de version PHP) ;
3. `phpstan analyse` (niveau 5) ;
4. `php bin/console tailwind:build --env=test` (CSS compilé) ;
5. `phpunit`.

L'étape Tailwind est indispensable : en environnement `test`, le bundle
Symfonycasts Tailwind ne compile pas le CSS à la demande (`strict_mode: false`).
Sans `var/tailwind/app.built.css`, l'AssetMapper échoue sur l'`@import
'tailwindcss'` de `assets/styles/app.css`, et toutes les pages HTML répondent
500. Sur un poste où le CSS a déjà été construit (via `symfony serve` ou un
précédent `tailwind:build`), cette étape ne change rien.

Chaque outil peut aussi être lancé séparément :

```bash
php vendor/bin/php-cs-fixer fix --dry-run --diff
php vendor/bin/rector process --dry-run
php vendor/bin/phpstan analyse
php bin/console tailwind:build --env=test
php bin/phpunit
```

La CI GitHub Actions (`.github/workflows/ci.yaml`) rejoue `composer ci` sur
chaque pull request, avec une matrice `UTC` / `Europe/Paris` pour vérifier que
le code ne dépend pas du fuseau horaire du serveur.
