# Tassi pour WooCommerce

Frais de port, expéditions, étiquettes et suivi avec l'API logistique [Tassi](https://docs.tassi.pro).

## Installation (développement)

```bash
git clone git@github.com:Tassi-pro/tassi-woocommerce.git wp-content/plugins/tassi-woocommerce
cd wp-content/plugins/tassi-woocommerce
composer install
```

Puis activez « Tassi pour WooCommerce » dans Extensions. WooCommerce doit être actif.

Le plugin s'appuie sur la bibliothèque officielle [`tassi/tassi-php`](https://github.com/Tassi-pro/tassi-php)
(branche `feat/dayane-work` en attendant la v0.1.0 sur Packagist). `composer install` a besoin d'un
accès en lecture à ce dépôt : si Composer demande un jeton GitHub, créez-en un
(<https://github.com/settings/tokens>, droit `repo`) et enregistrez-le avec
`composer config --global github-oauth.github.com <jeton>`.

Les appels HTTP passent par `wp_remote_request()` (adaptateur PSR-18 `src/Http/WpPsr18Client.php`),
avec `nyholm/psr7` pour les objets requête/réponse : ni Guzzle ni Symfony HttpClient.

> **Avant une publication** : préfixer les dépendances avec [Strauss](https://github.com/BrianHenryIE/strauss)
> (préfixe `TassiWC\Vendor\`) pour éviter les conflits avec d'autres plugins qui embarquent
> `nyholm/psr7` ou les interfaces PSR dans une autre version.

Prérequis : WordPress 6.5+, WooCommerce 8.0+, PHP 8.1+.

## Configuration

1. **WooCommerce › Réglages › Expédition › Tassi** : environnement et clé secrète `tassi_sec_…`
   (enregistrer), puis **point de collecte** : choisir un point existant du compte dans la liste, ou
   en créer un avec le formulaire « Créer un nouveau point de collecte » (nom, adresse, ville, pays,
   téléphone, **latitude et longitude**, horaires). À la création, le plugin sélectionne le point,
   règle le pays d'origine et vérifie qu'un tarif test fonctionne depuis ce point.
   La clé est chiffrée en base et n'est jamais réaffichée. En développement, vous pouvez aussi
   la définir dans `wp-config.php` : `define('TASSI_API_KEY', getenv('TASSI_API_KEY'));`
2. **WooCommerce › Réglages › Expédition › Zones** : ajoutez la méthode « Tassi » aux zones voulues
   (options proposées, frais de secours).
3. **Produits** : renseignez le poids. Pour l'international, renseignez aussi le
   **Commodity code** (code SH) et le **Country of origin** dans la section « Customs »
   de l'onglet Expédition (WooCommerce 11.3+). Sur une version plus ancienne de
   WooCommerce, le plugin ajoute ses propres champs « Code SH » et « Pays d'origine ».

## Expéditions

Quand une commande livrée par Tassi passe à l'état **En cours** (*Processing*, commande payée),
le plugin crée l'expédition chez Tassi puis confirme l'option choisie par le client, en arrière-plan
(Action Scheduler, groupe `tassi`). La confirmation bloque le prix sur le wallet Tassi.

- Chaque appel envoie une `Idempotency-Key` dérivée de la commande : un nouvel essai ne crée jamais
  une deuxième expédition et ne bloque jamais l'argent deux fois.
- Panne réseau ou erreur 5xx : jusqu'à 3 nouveaux essais automatiques, espacés de 5, 10 puis 15 minutes.
- Erreur à corriger (adresse incomplète, code SH manquant, solde insuffisant…) : une note est ajoutée
  à la commande. Après correction, utilisez l'action de commande
  **« Tassi : créer ou relancer l'expédition »**.
- Commande payée au tarif de secours : l'expédition est créée mais pas confirmée ; le marchand
  vérifie le prix puis relance avec la même action.

### Suivi et étiquette

La page de chaque commande expédiée par Tassi affiche un encadré **Expédition Tassi** : numéro de suivi,
statut (fourni par les transporteurs, jamais modifié par la boutique), livraison estimée, droits et taxes
estimés à l'international, derniers événements de suivi. Les informations sont gardées 5 minutes ;
le bouton **Actualiser** les relit tout de suite.

Le bouton **Télécharger l'étiquette** relit le lien du PDF au moment du clic (il expire au bout de
2 heures). L'étiquette n'existe qu'une fois qu'un transporteur a accepté le transport.

Le client voit son numéro de suivi dans le détail de sa commande (Mon compte et page de confirmation).

### Webhooks

Tassi prévient la boutique à chaque changement de statut d'un colis (`package.<statut>`).
Adresse de réception : `https://votre-boutique/wp-json/tassi-wc/v1/webhook`.

Dans **WooCommerce › Réglages › Expédition › Tassi › Webhooks**, le bouton
**Déclarer cette adresse chez Tassi** crée l'endpoint et enregistre son secret (renvoyé une seule fois),
chiffré. **Envoyer un test** demande à Tassi un événement de test.
Tassi exige une adresse HTTPS publique : un site local ne peut pas recevoir de webhooks.

À la réception, le plugin :
- vérifie la signature `Tassi-Signature` sur le corps brut (HMAC-SHA256, ±5 minutes), sinon répond `400` ;
- ignore un événement déjà reçu (même `id`) et un événement plus ancien que l'état connu ;
- répond `200` immédiatement et traite l'événement en arrière-plan ;
- ajoute une note à la commande ; un colis livré fait passer une commande « En cours » à « Terminée ».

### Synchronisation de secours

Toutes les heures (Action Scheduler, action `tassi_wc_sync_packages`), le plugin relit chez Tassi
le statut des colis confirmés et pas encore arrivés (commandes « En cours » ou « En attente » de moins
de 60 jours, 50 par passage). Si un webhook a été perdu, la commande est quand même mise à jour.
La tâche est arrêtée à la désactivation du plugin.

### Annulation

Quand une commande passe à **Annulée**, le plugin annule l'expédition chez Tassi
(`POST /shipments/{id}/cancel`, avec `Idempotency-Key`). C'est possible tant que le colis n'est pas
parti en transit ; sinon, une note explique le refus de Tassi. Une commande annulée avant la création
de son expédition n'est jamais envoyée à Tassi.

Tassi exige le **téléphone du destinataire**. Rendez le champ téléphone obligatoire au paiement
(éditeur de la page Paiement › bloc Adresse › Téléphone « obligatoire »), sinon les commandes sans
téléphone seront bloquées avec une note.

La boutique doit être en euros. Les erreurs sont journalisées dans
**WooCommerce › État › Journaux** (source `tassi`).

## Tests

```bash
composer install
composer test
```

Les tests unitaires n'utilisent ni WordPress ni le réseau.

Tests d'intégration contre la **sandbox** (parcours réel : tarifs, création, rejeu de la clé
d'idempotence, confirmation, annulation ; erreurs 401, 404 et validation) :

```bash
TASSI_API_KEY=tassi_sec_... TASSI_PICKUP_POINT_ID=112 composer test:integration
```

Ils bloquent environ 11 € fictifs puis annulent l'expédition. **Jamais avec une clé de production.** La vérification des signatures est faite
par `tassi-php` (`Tassi\Webhook`) et testée dans la bibliothèque ; pour vérifier la version installée contre
l'exemple officiel, copiez le corps de l'exemple de https://docs.tassi.pro/fr/webhooks/signatures
tel quel, sur une seule ligne et sans retour à la ligne final, dans
`tests/fixtures/webhook-signature-example.json`.

## Licence

MIT
