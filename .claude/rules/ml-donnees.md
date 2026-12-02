---
paths:
  - "ml/**"
---
# Données du module ML

- Le repo est public. Aucun texte de mail réel (même anonymisé) dans un fichier versionné : tests, fixtures,
  notebooks (sorties comprises), rapports, messages de commit. Les fixtures de test sont inventées.
- `ml/data/raw/`, `ml/data/anonymized/`, `ml/data/labels/` et `ml/models/` sont ignorés par Git. Seuls
  `ml/data/synthetic/`, `ml/data/splits.json` (identifiants hachés) et des statistiques agrégées sont versionnés.
- Pour regarder des exemples, lire `ml/data/anonymized/`, jamais `raw/`.
- Un notebook qui affiche des exemples passe par `stagepilot_ml.display.show_examples()`, qui n'affiche du texte
  réel que si `SHOW_REAL_TEXT=1` (jamais dans la version commitée).
- L'évaluation se fait sur des vraies réponses uniquement ; le synthétique ne sert qu'à l'entraînement.
- Graine aléatoire fixée (`SEED = 42`) partout ; le découpage vient de `ml/data/splits.json`, jamais recalculé.
