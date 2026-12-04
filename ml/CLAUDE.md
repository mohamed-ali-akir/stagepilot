# Module ML de StagePilot

Plan, jalons, décisions : `SPEC.md`. Règles sur les données : `.claude/rules/ml-donnees.md` (repo public).

## Commandes (depuis `ml/`)

| But | Linux / macOS | Windows (PowerShell) |
|---|---|---|
| Installer | `make install` | `py -m venv .venv; .venv\Scripts\pip install -r requirements-lock.txt; .venv\Scripts\pip install --no-deps -e .` puis le modèle spaCy (URL et empreinte dans `Makefile`) |
| Vérifier | `make check` | `py check.py` |
| Un test | `.venv/bin/python -m pytest tests/test_x.py -k nom` | `.venv\Scripts\python -m pytest tests\test_x.py -k nom` |

`check.py` enchaîne ruff (lint + format), mypy strict et pytest ; il utilise `.venv` s'il existe.
Depuis la racine : `composer check` lance aussi `ml/check.py`.

## Conventions

- Python 3.12+, typage strict (mypy `strict = true`), ruff (longueur 120). Code et commentaires en anglais,
  textes affichés et documentation en français.
- Constantes partagées (chemins, `LABELS`, `SEED`) dans `stagepilot_ml/config.py`, jamais redéfinies ailleurs.
- Un notebook n'implémente rien : il appelle des fonctions de `stagepilot_ml` (testées) et explique.
- Fixtures de test inventées à la main ; jamais un extrait de vrai mail.

## Pièges

- `data/raw/`, `data/anonymized/`, `data/labels/`, `models/` sont ignorés : un `git add -f` y est interdit (permission `deny`),
  et `tests/test_socle.py` échoue si un fichier privé est suivi par Git.
- Hugging Face est bloqué dans le conteneur cloud de développement : CamemBERT tourne sur Colab.
- Le modèle spaCy `fr_core_news_md` s'installe depuis GitHub (pas depuis PyPI) : voir `Makefile`.
