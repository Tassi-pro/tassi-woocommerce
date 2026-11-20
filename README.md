# Tassi pour WooCommerce

Frais de port, expéditions, étiquettes et suivi avec l'API logistique [Tassi](https://docs.tassi.pro).

## Installation (développement)

```bash
git clone git@github.com:Tassi-pro/tassi-woocommerce.git wp-content/plugins/tassi-woocommerce
cd wp-content/plugins/tassi-woocommerce
composer install
```

Puis activez « Tassi pour WooCommerce » dans Extensions. WooCommerce doit être actif.

Prérequis : WordPress 6.5+, WooCommerce 8.0+, PHP 8.1+.

## Configuration

1. **WooCommerce › Réglages › Expédition › Tassi** : environnement, clé secrète `tassi_sec_…`,
   ID du point de collecte, pays du point de collecte.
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

Tassi exige le **téléphone du destinataire**. Rendez le champ téléphone obligatoire au paiement
(éditeur de la page Paiement › bloc Adresse › Téléphone « obligatoire »), sinon les commandes sans
téléphone seront bloquées avec une note.

La boutique doit être en euros. Les erreurs sont journalisées dans
**WooCommerce › État › Journaux** (source `tassi`).

## Licence

MIT
