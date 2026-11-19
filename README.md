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

La boutique doit être en euros. Les erreurs sont journalisées dans
**WooCommerce › État › Journaux** (source `tassi`).

## Licence

MIT