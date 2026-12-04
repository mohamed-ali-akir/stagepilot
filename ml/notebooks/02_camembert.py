# ---
# jupyter:
#   accelerator: GPU
#   colab:
#     gpuType: T4
#     provenance: []
#   jupytext:
#     formats: py:percent,ipynb
#     text_representation:
#       extension: .py
#       format_name: percent
#   kernelspec:
#     display_name: Python 3
#     language: python
#     name: python3
# ---

# %% [markdown]
# # 02 — Modèle avancé : CamemBERT affiné (*fine-tuning*)
#
# **À exécuter sur Google Colab avec un GPU** (Exécution → Modifier le type d'exécution → GPU T4).
# Durée : environ 30 à 45 minutes.
#
# **Question** : un modèle de langue pré-entraîné sur du français, CamemBERT, fait-il mieux que le modèle de
# référence (TF-IDF + régression logistique, notebook 01) ? Et le gain justifie-t-il le coût ?
#
# Pour une comparaison honnête, tout est identique à la baseline : mêmes vraies réponses, **même découpage**
# (`data/splits.json`), même rôle des plis (test = pli *k*, validation = pli *k + 1*), mêmes métriques (code du paquet
# `stagepilot_ml`), test uniquement sur de vraies réponses.
#
# **Avant de commencer** : il faut le fichier privé `colab_bundle.jsonl`, produit en local par
# `python -m stagepilot_ml.dataset bundle` (vraies réponses anonymisées, étiquettes, pli, prédiction de la
# baseline). Il n'est jamais dans Git. Colab le demandera plus bas.

# %%
REPO = "mohamed-ali-akir/stagepilot"
BRANCH = "ml/classification-reponses"  # "main" une fois la pull request fusionnée

# %pip install --quiet "transformers>=4.44" "accelerate>=0.33" sentencepiece
# %pip install --quiet --no-deps "git+https://github.com/{REPO}@{BRANCH}#subdirectory=ml"

# %% [markdown]
# ## 1. Les données
#
# Le synthétique est public (téléchargé depuis le dépôt) ; les vraies réponses viennent du fichier privé.

# %%
import json
import time
import urllib.request
from pathlib import Path

import matplotlib.pyplot as plt
import numpy as np
import pandas as pd
import torch

from stagepilot_ml.config import LABELS
from stagepilot_ml.evaluate import bootstrap_macro_f1, choose_production_model, confusion, mcnemar, report
from stagepilot_ml.finetune import FinetuneConfig, cross_validate, ensemble, freeze, seconds_per_reply

raw = f"https://raw.githubusercontent.com/{REPO}/{BRANCH}/ml"
synthetic = [json.loads(line) for line in urllib.request.urlopen(f"{raw}/data/synthetic/replies.jsonl").read().decode().splitlines() if line]

bundle = Path("colab_bundle.jsonl")
if not bundle.exists():
    from google.colab import files  # type: ignore[import-not-found]

    files.upload()  # choisir colab_bundle.jsonl
real = [json.loads(line) for line in bundle.read_text(encoding="utf-8").splitlines() if line]
folds = {r["id"]: r["fold"] for r in real}

device = "cuda" if torch.cuda.is_available() else "cpu"
print(f"{len(real)} vraies réponses, {len(synthetic)} synthétiques, appareil : {device}")
if device == "cpu":
    print("ATTENTION : pas de GPU, l'entraînement prendra des heures. Exécution → Modifier le type d'exécution → GPU.")

# %% [markdown]
# ## 2. Le principe : apprentissage par transfert
#
# **CamemBERT** est un modèle de type BERT (110 millions de paramètres, 12 couches) entraîné par l'INRIA sur
# 138 Go de texte français, à une tâche sans étiquette : deviner des mots masqués. Il a ainsi appris la langue :
# syntaxe, sens des mots selon le contexte, tournures polies d'un refus.
#
# **Affiner** (*fine-tuning*) : on ajoute au-dessus une petite couche de classification (5 sorties) et on continue
# l'entraînement sur nos exemples étiquetés. Le modèle n'apprend pas le français à partir de rien : il adapte ce
# qu'il sait déjà à notre tâche. C'est ce qui le rend utilisable avec quelques centaines d'exemples.
#
# Différence avec TF-IDF : TF-IDF compte des mots, sans ordre ni sens (« pas de stage » et « stage pas » se
# ressemblent ; « refuser » et « décliner » sont deux mots sans rapport). CamemBERT lit la phrase entière et sait
# que « décliner » et « ne pas donner suite » veulent dire la même chose.
#
# **Tokenisation** : le texte est découpé en sous-mots (« recrutement » → « ▁recrut », « ement ») ; on coupe à
# 256 sous-mots (une réponse fait environ 70 mots ; ce qui dépasse est surtout de la signature).

# %% [markdown]
# ## 3. Le risque : le surapprentissage, et les protections
#
# 110 millions de paramètres pour environ 360 exemples d'entraînement : le modèle peut **apprendre par cœur**
# l'entraînement (perte d'entraînement qui baisse toujours) et mal généraliser (score de validation qui stagne ou
# baisse). Protections utilisées (`stagepilot_ml/finetune.py`) :
#
# | Protection | Ce qu'elle fait |
# |---|---|
# | **Gel des couches basses** | les plongements et les 6 premières couches ne bougent pas ; seules les 6 du haut et la tête s'adaptent |
# | **Arrêt précoce** (*early stopping*) | à chaque époque, macro-F1 sur le pli de validation ; on s'arrête après 2 époques sans progrès et on garde la meilleure |
# | **Taux d'apprentissage faible** (2e-5) avec montée progressive (*warm-up*) | de petits pas, pour ne pas effacer ce que le modèle sait déjà |
# | **Pénalité sur les poids** (*weight decay* 0,01) | décourage les poids extrêmes |
# | **Poids des classes** dans la perte | une erreur sur une classe rare coûte plus cher (comme `class_weight="balanced"` de la baseline) |
# | **Plusieurs graines** (42, 43, 44) | le résultat d'un affinage varie d'un tirage à l'autre : on rapporte la moyenne et l'écart |

# %%
config = FinetuneConfig()
print(config)

# %% [markdown]
# ## 4. Entraînement, validation croisée, 3 graines
#
# Même protocole que la baseline, pli par pli : le pli de validation sert à choisir le **nombre d'époques** (arrêt
# précoce), comme il servait à choisir `C` ; puis le modèle est réentraîné depuis le début sur entraînement +
# validation pendant ce nombre d'époques, et prédit le pli de test. Les deux modèles voient donc les mêmes données.
#
# 5 plis × 3 graines × 2 entraînements = 30 affinages (une à deux minutes chacun sur un GPU T4).

# %%
started = time.perf_counter()
results = []
for seed in config.seeds:
    result = cross_validate(real, synthetic, folds, config, device, seed)
    results.append(result)
    score = report(result.truth, result.predicted)["macro_f1"]
    print(f"graine {seed} : macro-F1 = {score:.3f}, époques retenues {result.best_epochs}, {result.seconds / 60:.1f} min")
training_minutes = (time.perf_counter() - started) / 60

# %% [markdown]
# ### Courbes d'apprentissage (première graine)
#
# Le signe du surapprentissage : la perte d'entraînement continue de baisser alors que la perte de validation
# remonte. L'arrêt précoce s'arrête avant. Les deux pertes sont calculées de la même façon (pondérée par classe) ;
# celle d'entraînement est mesurée avec le *dropout* actif, d'où un petit écart normal.

# %%
fig, axes = plt.subplots(1, 5, figsize=(16, 3), sharey=True)
for fold, (ax, history) in enumerate(zip(axes, results[0].histories, strict=False)):
    ax.plot([e.epoch for e in history], [e.train_loss for e in history], marker="o", label="perte entraînement")
    ax.plot([e.epoch for e in history], [e.val_loss for e in history], marker="o", label="perte validation")
    ax.plot([e.epoch for e in history], [e.val_macro_f1 for e in history], marker="s", label="macro-F1 validation")
    ax.set_title(f"pli de test {fold}")
    ax.set_xlabel("époque")
axes[0].legend(fontsize=7)
plt.tight_layout()
plt.show()

# %% [markdown]
# ## 5. Comparaison avec la baseline
#
# Les prédictions de la baseline voyagent avec les données (colonne `baseline` du fichier) : la comparaison se fait
# **réponse par réponse**, sur les mêmes 87 réponses.
#
# Pour ne pas dépendre d'une graine chanceuse, CamemBERT est jugé sur l'**ensemble des 3 graines** (probabilités
# moyennées réponse par réponse) : le même jeu de prédictions sert au score, à l'intervalle de confiance et au test.
# La moyenne et l'écart-type par graine montrent en plus la stabilité.

# %%
by_id = {r["id"]: r for r in real}
combined = ensemble(results)
truth = [by_id[i]["label"] for i in combined.ids]
baseline_pred = [by_id[i]["baseline"] for i in combined.ids]
baseline_report = report(truth, baseline_pred)
camembert_report = report(combined.truth, combined.predicted)
per_seed = [report(r.truth, r.predicted)["macro_f1"] for r in results]
test = mcnemar(truth, baseline_pred, combined.predicted)
WITHOUT_INTERVIEW = [label for label in LABELS if label != "entretien"]

comparison = pd.DataFrame(
    [
        {
            "modèle": "TF-IDF + régression logistique",
            "macro-F1": f"{baseline_report['macro_f1']:.2f}",
            "IC 95 %": "{:.2f} – {:.2f}".format(*bootstrap_macro_f1(truth, baseline_pred)),
            "sans entretien": f"{report(truth, baseline_pred, WITHOUT_INTERVIEW)['macro_f1']:.2f}",
            "exactitude": f"{baseline_report['accuracy']:.2f}",
            "par graine": "—",
        },
        {
            "modèle": "CamemBERT (ensemble de 3 graines)",
            "macro-F1": f"{camembert_report['macro_f1']:.2f}",
            "IC 95 %": "{:.2f} – {:.2f}".format(*bootstrap_macro_f1(combined.truth, combined.predicted)),
            "sans entretien": f"{report(combined.truth, combined.predicted, WITHOUT_INTERVIEW)['macro_f1']:.2f}",
            "exactitude": f"{camembert_report['accuracy']:.2f}",
            "par graine": f"{np.mean(per_seed):.2f} ± {np.std(per_seed):.2f}",
        },
    ]
)
display(comparison)  # noqa: F821
display(pd.DataFrame({"baseline": {k: v["f1"] for k, v in baseline_report["par_classe"].items()}, "camembert": {k: v["f1"] for k, v in camembert_report["par_classe"].items()}}).round(2))  # noqa: F821
print(f"McNemar : {test['seul_le_premier']} réponses justes seulement pour la baseline, "
      f"{test['seul_le_second']} seulement pour CamemBERT, p = {test['p_value']:.3f}")

# %% [markdown]
# **Le test de McNemar** compare deux modèles sur les mêmes réponses. Seules comptent celles où un seul des deux a
# raison ; si les deux modèles se valaient, ces réponses se répartiraient à peu près moitié-moitié. La *p-value* est
# la probabilité d'observer une répartition au moins aussi déséquilibrée par hasard. Au-dessus de 0,05, on ne peut
# pas conclure qu'un modèle est meilleur que l'autre **sur ces données**.

# %%
matrix = np.array(confusion(combined.truth, combined.predicted))
fig, ax = plt.subplots(figsize=(5, 4))
ax.imshow(matrix, cmap="Greens")
ax.set_xticks(range(len(LABELS)), LABELS, rotation=45, ha="right")
ax.set_yticks(range(len(LABELS)), LABELS)
for i in range(len(LABELS)):
    for j in range(len(LABELS)):
        ax.text(j, i, matrix[i, j], ha="center", va="center")
ax.set_xlabel("classe prédite")
ax.set_ylabel("vraie classe")
ax.set_title("CamemBERT, ensemble de 3 graines (prédictions hors pli)")
plt.tight_layout()
plt.show()

# %% [markdown]
# ## 6. Expérience complémentaire : sans gel des couches
#
# Pour vérifier que le gel aide, une graine avec toutes les couches entraînées.

# %%
first_seed = config.seeds[0]
unfrozen_config = FinetuneConfig(frozen_layers=0, seeds=(first_seed,))
unfrozen = cross_validate(real, synthetic, folds, unfrozen_config, device, first_seed)
print(f"sans gel : macro-F1 = {report(unfrozen.truth, unfrozen.predicted)['macro_f1']:.3f} "
      f"(avec gel, même graine : {per_seed[0]:.3f}) ; époques retenues {unfrozen.best_epochs}")

# %% [markdown]
# ## 7. Le coût

# %%
from transformers import AutoModelForSequenceClassification, AutoTokenizer  # noqa: E402

model = AutoModelForSequenceClassification.from_pretrained(
    config.model_name, revision=config.model_revision, num_labels=len(LABELS)
)
tokenizer = AutoTokenizer.from_pretrained(config.model_name, revision=config.model_revision)
parameters = sum(p.numel() for p in model.parameters())
trainable = freeze(model, config.frozen_layers)
sample = [r["text"] for r in real[:32]]


cost = {
    "parametres": parameters,
    "parametres_entraines": trainable,
    "taille_mo": round(parameters * 4 / 1e6),
    "minutes_entrainement_3_graines_5_plis": round(training_minutes, 1),
    "secondes_par_reponse_cpu": round(seconds_per_reply(model, tokenizer, sample, config, "cpu"), 3),
}
if device == "cuda":
    cost["secondes_par_reponse_gpu"] = round(seconds_per_reply(model, tokenizer, sample, config, "cuda"), 4)
display(pd.Series(cost))  # noqa: F821

# %% [markdown]
# ## 8. Le gain justifie-t-il le coût ?
#
# À lire avec les chiffres ci-dessus (ils sont aussi dans `camembert.json`) :
#
# | | TF-IDF + régression logistique | CamemBERT |
# |---|---|---|
# | Taille du modèle | quelques Mo (exporté en JSON, voir le README) | environ 440 Mo |
# | Prédiction d'une réponse, sur CPU | moins d'une milliseconde | voir le tableau du coût |
# | Entraînement | une minute sur un ordinateur portable | une demi-heure sur un GPU |
# | Hébergement | tient dans l'offre gratuite d'alwaysdata (Python pur) | demande plusieurs centaines de Mo de RAM et PyTorch |
# | Explicabilité | on lit les mots qui pèsent | boîte noire (il faudrait des outils comme SHAP) |
#
# **Règle de décision fixée avant de voir les résultats** (`evaluate.choose_production_model`, testée) : CamemBERT ne
# remplace la baseline en production que si le macro-F1 de son ensemble dépasse celui de la baseline **de plus de
# 0,05** et que le test de McNemar, sur les mêmes prédictions, donne p < 0,05.
# Sinon, la différence n'est pas démontrée sur 87 réponses, et le modèle léger reste le meilleur choix.

# %%
gain = camembert_report["macro_f1"] - baseline_report["macro_f1"]
choice = choose_production_model(baseline_report["macro_f1"], camembert_report["macro_f1"], test["p_value"])
decision = "CamemBERT" if choice == "candidat" else "TF-IDF + régression logistique"
print(f"gain : {gain:+.3f} macro-F1, p = {test['p_value']:.3f} -> modèle retenu pour la production : {decision}")

summary = {
    "modele": config.model_name,
    "config": dict(config.__dict__),
    "protocole": "mêmes plis que la baseline (data/splits.json), test sur vraies réponses uniquement",
    "macro_f1_par_graine": dict(zip([str(s) for s in config.seeds], per_seed, strict=True)),
    "macro_f1_moyen_par_graine": float(np.mean(per_seed)),
    "macro_f1_ecart_type_par_graine": float(np.std(per_seed)),
    "ensemble": {
        **camembert_report,
        "ic95_macro_f1": bootstrap_macro_f1(combined.truth, combined.predicted),
        "macro_f1_sans_entretien": report(combined.truth, combined.predicted, WITHOUT_INTERVIEW)["macro_f1"],
    },
    "epoques_retenues": {str(r.seed): r.best_epochs for r in results},
    "sans_gel_premiere_graine": report(unfrozen.truth, unfrozen.predicted),
    "baseline_memes_reponses": {
        "macro_f1": baseline_report["macro_f1"],
        "accuracy": baseline_report["accuracy"],
        "macro_f1_sans_entretien": report(truth, baseline_pred, WITHOUT_INTERVIEW)["macro_f1"],
    },
    "mcnemar_baseline_vs_camembert": test,
    "matrice_confusion": {"ordre": list(LABELS), "valeurs": matrix.tolist()},
    "cout": cost,
    "gain_macro_f1": gain,
    "decision": decision,
}
Path("camembert.json").write_text(json.dumps(summary, indent=1, ensure_ascii=False), encoding="utf-8")
print("camembert.json écrit : à télécharger (Fichiers, à gauche) et à placer dans ml/reports/")
