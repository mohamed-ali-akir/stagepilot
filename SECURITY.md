# Politique de sécurité

StagePilot est un projet d'étudiant (BTS SIO SLAM). Il envoie des mails depuis la boîte Gmail de ses
utilisateurs : une faille peut avoir des conséquences réelles, et tout signalement est le bienvenu.

## Versions suivies

Seule la branche `main` est maintenue : c'est elle qui est déployée. Les correctifs de sécurité y sont publiés
directement.

## Signaler une vulnérabilité

**N'ouvrez pas d'issue publique** : elle rendrait la faille visible avant sa correction.

1. De préférence, utilisez le signalement privé de GitHub : onglet **Security** du dépôt, puis
   **Report a vulnerability**.
2. Si ce bouton n'apparaît pas, écrivez à l'adresse de contact indiquée dans les
   [mentions légales](https://akir.alwaysdata.net/mentions-legales) du site, avec « Sécurité StagePilot » en objet.

Merci d'indiquer :

- la page, la route ou le fichier concerné ;
- les étapes pour reproduire, avec un exemple de requête si possible ;
- ce qu'un attaquant pourrait obtenir ;
- la version testée (commit ou date).

## Ce à quoi vous pouvez vous attendre

| Étape | Délai visé |
|---|---|
| Accusé de réception | 3 jours ouvrés |
| Première analyse (faille confirmée ou non, gravité) | 10 jours |
| Correctif d'une faille haute ou critique | 30 jours |
| Correctif d'une faille moyenne ou faible | prochaine version |

Vous serez tenu au courant de l'avancement. Avec votre accord, vous serez cité dans la note du correctif.
Merci de laisser le temps de corriger avant toute publication.

## Règles pour les tests

Autorisé :

- installer le projet chez vous et le tester sans limite (`composer setup`, voir le README) ;
- utiliser le **compte de démonstration** du site en ligne pour comprendre l'application : ses données sont
  fictives et remises à zéro chaque nuit.

À ne pas faire sur le site en ligne :

- lancer un scanner automatique, tester en force des mots de passe ou saturer le service ;
- accéder aux données d'un autre utilisateur, les modifier ou les supprimer ;
- envoyer des mails à des tiers par l'application ;
- pratiquer l'hameçonnage ou toute attaque visant les utilisateurs, l'hébergeur ou Gmail.

Si vous accédez à une donnée personnelle par accident, arrêtez-vous là, ne la conservez pas et signalez-le.

## Hors périmètre

- Les failles des services tiers (alwaysdata, Gmail, API de l'État, fournisseurs d'IA) : à signaler à leur éditeur.
- Les constats sans conséquence exploitable : absence d'un en-tête facultatif, version d'un logiciel affichée,
  bonnes pratiques non suivies sans scénario d'attaque.
- Les limites connues et documentées dans [docs/SECURITY_AUDIT.md](docs/SECURITY_AUDIT.md), section
  « Recommandations restantes ».

## Ce qui est déjà en place

Un audit OWASP Top 10 a été mené sur le code : [docs/SECURITY_AUDIT.md](docs/SECURITY_AUDIT.md). À chaque
modification, un pipeline (`.github/workflows/security.yml`) relance l'analyse statique (Semgrep), l'audit des
dépendances, la recherche de secrets dans l'historique (Gitleaks) et un scan dynamique (OWASP ZAP) sur une
copie de l'application démarrée dans l'intégration continue.
