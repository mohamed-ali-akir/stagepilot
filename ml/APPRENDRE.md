# Apprendre avec ce projet

Une section par jalon : les choix importants (et ce qui a été écarté), une petite tâche à coder toi-même
avec le test qui la valide, et deux questions qu'un jury pourrait te poser.

## J1 — Socle et outillage

### Choix importants

1. **Une seule commande de vérification** (`composer check`, et `ml/check.py` pour Python). Écarté : laisser
   chaque outil à part. Avec une commande unique, la CI, le Stop hook et toi vérifiez exactement la même chose.
2. **Les règles de confidentialité sont dans des tests et des permissions, pas seulement dans une consigne.**
   `tests/test_socle.py` échoue si un fichier de `data/raw/` est suivi par Git ; `git add -f` est interdit.
   Écarté : « faire attention ». Une règle qui ne doit jamais être violée doit être vérifiée par une machine.
3. **Typage strict (mypy) dès le premier fichier.** Écarté : typer plus tard. En ML, beaucoup d'erreurs viennent
   de formes de données mal comprises (liste au lieu de tableau, chaîne au lieu d'entier) : le typage les attrape
   avant l'exécution.

### À toi de coder

Ajoute dans `stagepilot_ml/config.py` une fonction `label_index(label: str) -> int` qui renvoie la position
d'une classe dans `LABELS` et lève `ValueError` avec un message en français pour une classe inconnue.

Test qui la valide (à ajouter dans `tests/test_socle.py`) :

```python
import pytest
from stagepilot_ml.config import label_index

def test_label_index() -> None:
    assert label_index("entretien") == 0
    assert label_index("autre") == 4
    with pytest.raises(ValueError, match="inconnue"):
        label_index("peut-être")
```

### Questions possibles

- *Pourquoi fixer une graine aléatoire (`SEED = 42`) ?* Pour que deux exécutions donnent exactement les mêmes
  découpages et les mêmes résultats : sans ça, on ne sait pas si une différence vient d'un changement ou du hasard.
- *Pourquoi ne pas versionner les données, même anonymisées ?* Le dépôt est public, et l'anonymisation
  automatique n'est jamais parfaite (ré-identification par le contexte). Notion : **données personnelles, RGPD,
  minimisation**.
