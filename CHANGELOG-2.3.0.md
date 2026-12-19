# BIHR Synch 2.3.0

## Mise à jour

Sauvegarder la base et les fichiers, puis tester le ZIP sur une copie de la boutique. Suspendre les imports actifs avant de remplacer le plugin complet. Les nouveaux fichiers des dossiers admin/modules et includes/modules sont indispensables. Aucun changement de schéma ni réimport de produits n’est requis par cette version par rapport à la 2.2.0.

## Assistant

Dans WordPress, ouvrir **BIHR → Assistant de configuration** avec un compte administrateur. Une boutique déjà configurée peut continuer à fonctionner sans ouvrir l’assistant.

1. **Boutique** vérifie WooCommerce, OpenSSL et l’écriture dans le dossier des catalogues.
2. **Connexion** contacte BIHR pour valider l’accès avant de remplacer les identifiants. Laisser le mot de passe vide pour conserver celui du même compte.
3. **Stocks** conserve la programmation existante par défaut. Les autres choix permettent une synchronisation manuelle, quotidienne ou chaque dimanche à l’heure de la boutique. Le passage en mode manuel n’interrompt pas un lot déjà démarré.
4. **Vérification** présente les réglages enregistrés et le mode de transmission des commandes. Vérifier le destinataire et la validation automatique avant la mise en service.

Les réglages validés s’appliquent à toute la boutique à chaque étape. Le bouton Retour permet de les modifier. La progression est propre à chaque administrateur. L’assistant ne déclenche aucun achat ni import. À la première connexion sans réglage de commande existant, la transmission et la validation automatiques sont désactivées.

## Maintenance

Les deux classes principales conservent leurs méthodes publiques et protégées. Neuf modules regroupent les actions d’administration et sept modules organisent la logique produit et catalogue. Trois classes distinctes gèrent les images, la connexion et la planification des stocks. La file d’images peut désormais traiter un lot sans charger les composants de tarification ou d’enrichissement IA.

Les tests utilisent une boutique WordPress Playground locale avec WooCommerce et des réponses HTTP simulées. La connexion à un vrai compte et le comportement de la boutique en production restent à vérifier.
