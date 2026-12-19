# Tests de BIHR Synch

## WordPress et WooCommerce

Utiliser une boutique WordPress Playground **vierge et jetable**. Les fixtures créent des produits, des médias, une commande et des options, et modifient le nom du site en fin de test. Ne jamais utiliser ce scénario sur une boutique réelle.

Depuis la racine du dépôt, avec Node 24, WordPress Playground CLI 3.1.71 et WooCommerce 9.9.5 décompressé dans le dossier voisin `woocommerce`, exécuter les commandes suivantes. Le serveur requiert l’accès au téléchargement de WordPress ou son archive en cache.

```sh
node tests/blueprint.js > /tmp/bihr-tests.json
wp-playground-cli server --workers=2 --php=8.3 --port=9422 \
  --wp=https://codeload.github.com/WordPress/WordPress/zip/refs/tags/6.8.2 \
  --mount "$PWD/../woocommerce:/wordpress/wp-content/plugins/woocommerce" \
  --mount "$PWD:/wordpress/wp-content/plugins/bihr-synch" \
  --blueprint=/tmp/bihr-tests.json
```

Attendre la fin du blueprint puis vérifier dans un second terminal que le marqueur final a été écrit.

```sh
curl -fsS 'http://127.0.0.1:9422/?rest_route=/' | python3 -c "import json,sys; assert json.load(sys.stdin)['name']=='Tests BIHR OK'"
```

Le scénario de configuration teste les quatre étapes, les droits, le retour arrière, les identifiants invalides, la conservation du mot de passe et le passage du mode hebdomadaire au mode manuel. Il utilise un faux compte uniquement dans la boutique jetable.

Les requêtes de test de connexion, d’images, de stocks et de tarifs passent par le filtre WordPress `pre_http_request`. Les vérifications couvrent la file d’images et la reprise sur lien actualisé, le verrouillage, les tâches de fond, le stock invalide, les permissions REST, les catégories, la confidentialité des journaux, les commandes annulées, le rendu du panneau et les réponses invalides du catalogue.

## Interface

Depuis la racine du dépôt, installer les dépendances dans un dossier de test indépendant.

```sh
npm install --prefix /tmp/bihr-js jquery@3.7.1 jsdom@26
NODE_PATH=/tmp/bihr-js/node_modules node tests/activity.cjs
NODE_PATH=/tmp/bihr-js/node_modules node tests/images.cjs
```

Les tests pilotent les scripts avec un DOM simulé et des réponses AJAX contrôlées. Ils vérifient les compteurs, les erreurs, les lots lents et la fin de traitement.

Le scénario 3.0 utilise une archive Extended simulée. Il vérifie la pause, la reprise à partir d’un lot d’une ligne, les tarifs et stocks, la création facultative avec image, le second passage sans modification, l’arrêt, le menu classique et la synchronisation rapide. Le filtre bihrwi_parallel_images désactive le réseau parallèle pour utiliser les réponses simulées de WordPress. Exécuter également `node tests/workflow.cjs` avec jsdom disponible.

Le test autonome `php tests/reader.php.test` vérifie la reprise CSV sur 68 131 lignes, avec BOM, descriptions multilignes, prix décimaux et stocks nuls ou inconnus.
