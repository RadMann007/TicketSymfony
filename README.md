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

## Étiquettes

Le vocabulaire est partagé et géré par les administrateurs sur `/admin/tags`
(nom + couleur). Les autres utilisateurs se contentent de cocher les étiquettes
existantes sur un ticket, sans pouvoir en créer.

La liste et le Kanban se filtrent par une ou plusieurs étiquettes
(`?tag=<id>` ou `?tag=<id1>,<id2>`) : un ticket doit alors porter toutes les
étiquettes cochées. L'export CSV ajoute une colonne « Étiquettes », le tableau
de bord répartit les tickets non terminés par étiquette. L'historique du ticket
enregistre les ajouts et retraits d'étiquettes, y compris lorsqu'un
administrateur supprime une étiquette du vocabulaire : un événement « Étiquettes
modifiées » est alors créé pour chaque ticket concerné. La cascade SQL
(`ticket_tag`) retire l'étiquette des tickets sans jamais supprimer les tickets.

## Tests

```bash
php bin/phpunit
```
