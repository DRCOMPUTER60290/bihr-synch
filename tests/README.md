### Test de la file d’images

Utiliser une instance WordPress Playground **vierge et jetable** avec WooCommerce et BIHR activés. Le test crée trois produits, des médias et des options. Il simule les réponses HTTP dans WordPress.

Depuis la racine du dépôt, générer un blueprint pour les deux plugins déjà montés dans wp-content/plugins, puis utiliser ce fichier avec l’option `--blueprint` du serveur Playground.

```sh
node <<'JS' > /tmp/bihr-test.json
const code = require('fs').readFileSync('tests/image-queue.php.test', 'utf8')
    .replace('<?php', "<?php define('BIHR_TEST_STORE', true);");
console.log(JSON.stringify({steps: [
    {step:'activatePlugin', pluginPath:'woocommerce/woocommerce.php'},
    {step:'activatePlugin', pluginPath:'bihr-synch/bihr-woocommerce-importer.php'},
    {step:'runPHP', code}
]}));
JS
```

Une assertion échouée interrompt le blueprint. Après démarrage, vérifier que la route `/?rest_route=/wc/store/v1/products` renvoie les trois produits good, extra et missing avec une image chacun.
