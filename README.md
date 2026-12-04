# kintai-bundle-timeclock

Bundle officiel **pointage** de Kintai (slug `timeclock`) : entrée et sortie des employés, historique, corrections par les
gérants (avec journal) et fourniture des heures réelles au noyau (`fournisseursPointages()`, contrat révision 3).

## Fonctionnement

- **Page** `/extensions/timeclock` (menu « Pointage ») : pointer l'arrivée et le départ, historique de la période (30 jours par
  défaut), en heure du magasin. **Widget** « Pointer » sur le tableau de bord.
- **Pointer** : pour soi seulement (l'utilisateur est celui de la session, jamais un identifiant de la requête). Il faut un
  compte actif, être membre actif d'un magasin actif et non supprimé, et détenir `timeclock.clock` **dans ce magasin**. Avec
  plusieurs magasins possibles, le choix est exigé. La sortie ne redemande pas le droit (un droit retiré ne laisse pas un employé
  bloqué en service).
- **Un seul pointage ouvert par employé**, imposé par la base : colonne `ouvert_pour` (= identifiant de l'employé tant que le
  pointage est ouvert, nulle ensuite) avec index unique. Un double clic ou deux onglets ne créent jamais deux pointages ouverts.
- **Heures** : stockées en UTC (`debut_utc`, `fin_utc`) ; `date_locale` = jour du début dans le fuseau du magasin. Les saisies de
  correction sont lues en heure du magasin.
- **Shift de rattachement** : à l'entrée, le shift non supprimé du même employé et magasin qui couvre l'instant (début dans les
  2 h à venir, fin non passée) est mémorisé (`shift_id`). La page de gestion affiche l'horaire prévu à côté du réel.
- **Lire les autres** (`timeclock.view`, par magasin ; rôle global = tous) : page `/extensions/timeclock/gestion`, filtrée par
  magasin et période. Sans `view`, rien d'autre que ses propres pointages.
- **Corriger / supprimer** (`timeclock.manage` dans le magasin du pointage) : motif obligatoire (255 caractères), pas de date dans
  le futur, fin non antérieure au début, pas de chevauchement avec un autre pointage du même employé, réouverture refusée si un
  autre pointage est ouvert. Le magasin d'un pointage ne change jamais. Chaque correction ou suppression (douce) est inscrite dans
  `timeclock_corrections` (anciennes et nouvelles valeurs, acteur, motif, date). Hors périmètre, pointage inconnu ou supprimé :
  **404** (aucune fuite).
- **Fournisseur de pointages** : `FournisseurTimeclock` renvoie au noyau les pointages non supprimés d'un magasin qui
  commencent dans la fenêtre demandée, en UTC (pointage ouvert : fin nulle). Une ligne invalide est ignorée seule.
- **Bundle désactivé** : plus de menu, de routes ni de widget, et le noyau ne reçoit plus de pointage ; les données restent.

## Permissions

`timeclock.clock`, `timeclock.view`, `timeclock.manage`. À l'activation, seul le rôle propriétaire les reçoit : les autres rôles
se règlent dans l'écran des rôles. Le middleware du noyau ne dit que « détenue quelque part » : le périmètre exact est revérifié
par magasin à chaque action (service `DroitsMagasin` du contrat, résolu par le conteneur : rôle global = toute l'organisation, sinon rôle limité au magasin).

## Couplage au noyau

Le bundle n'importe rien de l'application (`App\`). Il lit par requêtes les tables du noyau `users` (`actif`), `stores` (`nom`,
`fuseau`, `actif`, `deleted_at`), `store_user` (`actif`) et `shifts` (`debut_utc`, `fin_utc`, `deleted_at`) : un changement de ce
schéma côté noyau est à répercuter dans `Pointeuse`. Les droits par magasin passent par `Kintai\Contract\Droits\DroitsMagasin`.
Contrat : `contrat` 1, `contrat_revision` 6.

Au jour de ce bundle, **aucun écran du noyau ne consomme encore `Pointages`** : le fournisseur est prêt, mais le planning « réel vs
prévu » et les alertes de retard restent à écrire côté noyau.

## Non porté de l'ancien bundle (voir le plan 7.3, « Suite »)

- API REST `/api/v1/timeclocks/*`.
- File d'attente hors-ligne (`client_time`) et synchronisation PWA.
- Alertes de pointage oublié ou en retard, notification de l'employé lors d'une correction.
- Journal d'activité et webhooks du noyau (le contrat ne les expose pas : le bundle tient son propre journal).
- Fonctionnalité « pointage » activable par magasin, reprise des données de l'ancienne table `timeclocks`.

## Tests

```
../kintai-app/vendor/bin/phpunit
```

Les tests s'appuient sur `kintai-app` voisin (ou `KINTAI_APP_PATH`) pour le contrat et Illuminate, dans un mini-conteneur
(SQLite en mémoire, tables du noyau reproduites).

## Analyse statique

PHPStan niveau 6, sans baseline (`phpstan.neon`), lancé avec le binaire de l'application hôte, depuis la racine du bundle :

```
KINTAI_APP_PATH=D:/audri/Xamp/htdocs/kintai-app ../kintai-app/vendor/bin/phpstan analyse -c phpstan.neon --no-progress --memory-limit=1G
```
