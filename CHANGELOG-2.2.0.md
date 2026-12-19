# BIHR Synch 2.2.0

## Mise à jour

Sauvegarder la base et les fichiers avant mise à jour. Tester sur une copie de la boutique avec les envois réels de commandes désactivés. Terminer ou suspendre les lots actifs avant remplacement. Aucun nouvel import de produits n’est requis. La mise à jour conserve les tables existantes.

- Le panneau Activité apparaît sur l’accueil, les produits BIHR et les produits importés. Il se met en pause dans un onglet masqué.
- Les archives de catalogue sont écrites sur disque pendant le téléchargement. Les réponses authentifiées ne suivent plus de redirection. Vérifier la connexion si le fournisseur change de domaine.
- L’import navigateur envoie un lot à la fois. Les imports de fond utilisent des lots de 60 lignes au maximum et s’interrompent entre deux produits après environ 20 secondes. Une opération individuelle peut dépasser ce délai.
- Les stocks parcourent uniquement les produits publiés avec la métadonnée `_bihr_product_code`. La limite de débit reste de 1,1 seconde entre deux demandes dans un lot. Pour 68 131 produits, cela représente environ 21 heures au minimum, avant les délais de l’API et de WP-Cron. Une réponse invalide laisse la quantité existante intacte.
- Un cron serveur régulier est recommandé pour les grands catalogues. Si `DISABLE_WP_CRON` est actif, vérifier que le serveur déclenche bien les événements. L’indicateur de configuration ne prouve pas l’exécution du cron.
- Les commandes annulées et les demandes simultanées d’envoi pour une même commande sont bloquées. Après un délai d’attente réseau, vérifier le panier chez BIHR avant toute nouvelle tentative.
- Les imports et téléchargements en ligne de commande restent séparés. Éviter de traiter la même file avec WP-CLI et l’administration simultanément.

## Droits et journaux

L’authentification, les clés API, les journaux, la réinitialisation du catalogue, le déclenchement manuel du cron depuis les journaux et l’arrêt de processus CLI nécessitent désormais `manage_options`. Le suivi et les opérations courantes restent accessibles avec `manage_woocommerce`.

Le plugin retire des journaux les corps de réponses API identifiés, les extraits de jetons et les coordonnées de livraison. Les anciens journaux sont renommés sans réécriture du contenu. Ils peuvent encore contenir des informations sensibles. La vue affiche les 512 derniers Kio.

Les noms aléatoires réduisent la possibilité de découvrir les fichiers, sans constituer un contrôle d’accès. Interdire l’accès HTTP au dossier `wp-content/uploads/bihr-import/` sur le serveur, y compris au niveau du CDN. Vérifier les règles si le serveur ignore .htaccess. Pour les journaux, il est possible de définir `BIHRWI_LOG_DIR` dans wp-config.php avec un chemin absolu accessible en écriture hors de la racine web avant la mise à jour. Vérifier la migration et l’absence de fichiers anciens accessibles, notamment si les permissions empêchent leur déplacement.

## API REST

- `POST /bihr/v1/stock/sync` lance ou poursuit une synchronisation complète par lots. Les compteurs processed et updated sont cumulatifs. Le statut HTTP 202 indique une suite planifiée et 409 un lot déjà en cours.
- `POST /bihr/v1/images/download` utilise la file partagée avec l’administration et peut démarrer la poursuite en arrière-plan. Contrôler remaining, started, stopped et failed.
- `POST /bihr/v1/products/import-batch` accepte de 1 à 100 identifiants strictement positifs.
- Une commande non synchronisée ne renvoie plus une confirmation de succès.

## Limites de validation

Tests locaux avec WordPress 6.8.2, WooCommerce 9.9.5, PHP 8.3 et SQLite. Analyse syntaxique en PHP 7.4 et 8.3. Les services BIHR sont simulés. Aucun essai de charge MySQL sur les 68 131 produits, achat fournisseur, test de connexion réelle ou audit de sécurité externe n’a été effectué. La modernisation cible le suivi et les styles partagés. Certains formulaires et écrans historiques conservent leur mise en page.
