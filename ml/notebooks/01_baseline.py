# ---
# jupyter:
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
# # 01 — Modèle de référence : TF-IDF + régression logistique
#
# **Question** : peut-on classer automatiquement la réponse d'une entreprise à une candidature de stage
# (`entretien`, `positive`, `refus`, `auto_reply`, `autre`), et faire mieux que les règles écrites à la main
# qui existent déjà dans StagePilot ?
#
# Ce notebook construit le **modèle de référence** (la *baseline*) : un modèle simple, rapide, explicable.
# Tout modèle plus complexe (CamemBERT, notebook 02) devra prouver qu'il fait mieux, sur **exactement les mêmes
# données découpées de la même façon**.
#
# Règles suivies :
# - les scores sont mesurés **uniquement sur de vraies réponses** ; le synthétique (texte écrit par une IA) ne sert
#   qu'à l'entraînement ;
# - le texte des vraies réponses n'est jamais affiché dans ce notebook publié (dépôt public) : seulement des
#   identifiants, des étiquettes et des chiffres agrégés.
#
# Le code est dans le paquet `stagepilot_ml` (testé) ; ce notebook l'appelle et explique.

# %%
import json
import warnings

import matplotlib.pyplot as plt
import numpy as np
import pandas as pd

from stagepilot_ml import rules
from stagepilot_ml.baseline import cross_validate, top_features, train_final
from stagepilot_ml.config import LABELS, REPORTS_DIR, SEED
from stagepilot_ml.dataset import load_real, load_splits, load_synthetic, text_of
from stagepilot_ml.display import show_examples
from stagepilot_ml.evaluate import bootstrap_macro_f1, choose_threshold, confusion, coverage_curve, report

warnings.filterwarnings("ignore", category=UserWarning)
pd.set_option("display.max_colwidth", 120)
np.random.seed(SEED)

real = load_real()
synthetic = load_synthetic()
folds = load_splits()
if not real:
    raise SystemExit("Pas de vraies données étiquetées dans ce dossier : voir ml/docs/donnees.md.")
print(f"{len(real)} vraies réponses, {len(synthetic)} réponses synthétiques")

# %% [markdown]
# ## 1. Les données
#
# ### Répartition des classes
#
# Le problème principal saute aux yeux : **les vraies réponses sont très déséquilibrées**. La plupart des
# entreprises refusent ; une seule a proposé un entretien. Le jeu synthétique, lui, est équilibré (environ 60 par
# classe) : c'est justement pour ça qu'il a été écrit.

# %%
counts = pd.DataFrame(
    {
        "réelles": pd.Series([r["label"] for r in real]).value_counts(),
        "synthétiques": pd.Series([r["label"] for r in synthetic]).value_counts(),
    }
).reindex(LABELS).fillna(0).astype(int)
display(counts)  # noqa: F821
counts.plot.bar(figsize=(7, 3), title="Nombre de réponses par classe", rot=0)
plt.tight_layout()
plt.show()

# %% [markdown]
# ### Longueur des textes
#
# Les vraies réponses sont plus longues et plus variables que les synthétiques : signatures de dix lignes,
# bannières, mentions légales. Un modèle entraîné seulement sur le synthétique n'aura jamais vu ce « bruit ».

# %%
lengths = pd.DataFrame(
    [{"jeu": "réel", "classe": r["label"], "mots": len(text_of(r).split())} for r in real]
    + [{"jeu": "synthétique", "classe": r["label"], "mots": len(text_of(r).split())} for r in synthetic]
)
display(lengths.groupby(["jeu", "classe"])["mots"].describe()[["count", "min", "50%", "max"]].round(0))  # noqa: F821
lengths.boxplot(column="mots", by="jeu", figsize=(6, 3))
plt.suptitle("")
plt.title("Nombre de mots par réponse")
plt.show()

# %% [markdown]
# ## 2. Le découpage : validation croisée stratifiée et groupée
#
# Avec 87 réponses, garder 20 % pour le test laisserait 17 réponses, dont peut-être aucun entretien : le score ne
# voudrait rien dire. On utilise donc la **validation croisée en 5 plis** : chaque vraie réponse sert de test une
# fois, prédite par un modèle qui ne l'a jamais vue (prédictions « hors pli »).
#
# - **stratifiée** : le découpage essaie de donner à chaque pli sa part de chaque classe ;
# - **groupée** : deux messages du même fil, ou deux textes presque identiques (le même message automatique reçu de
#   dix entreprises, avec un objet ou un lien différent : similarité de Jaccard des triplets de mots ≥ 0,6), restent
#   dans le même pli. Sinon le modèle serait testé sur une copie de ce qu'il a appris (*fuite de données*), et le score serait
#   trop beau ;
# - **figée** : le découpage est enregistré dans `data/splits.json` et réutilisé tel quel par CamemBERT.
#
# Pour chaque pli *k* : test = pli *k*, validation = pli *k + 1* (pour choisir le réglage `C`), entraînement = le
# reste (plus le synthétique selon l'expérience).

# %%
split_table = pd.crosstab(pd.Series([folds[r["id"]] for r in real], name="pli"), pd.Series([r["label"] for r in real], name="classe"))
display(split_table.reindex(columns=LABELS, fill_value=0))  # noqa: F821

# %% [markdown]
# **Le regroupement l'emporte sur la stratification.** Plusieurs réponses `positive` viennent du même fil ou se
# ressemblent : elles doivent rester ensemble, et se retrouvent presque toutes dans le même pli. Conséquence : quand
# ce pli sert de test, l'entraînement ne contient presque aucune vraie réponse `positive` (le synthétique doit
# suffire), et quand il sert de validation, il est le seul à pouvoir guider le réglage sur cette classe. À l'inverse,
# le pli de validation de certains plis de test ne contient que des refus : le réglage `C` y est alors choisi sur
# le seul F1 de `refus`. C'est une limite du petit nombre de données, pas une fuite.

# %% [markdown]
# ## 3. La référence à battre : les règles actuelles
#
# StagePilot reconnaît déjà les réponses automatiques (expressions dans l'objet), et le prototype de 2026 repérait
# les refus (une longue expression régulière : « malheureusement », « pas en mesure »…). Tout le reste devient
# `autre`. Ces règles ne savent pas reconnaître un entretien ni un intérêt.
#
# **Les métriques** :
# - **précision** d'une classe : parmi les réponses que le modèle range dans cette classe, la part qui y est vraiment ;
# - **rappel** : parmi les réponses de cette classe, la part que le modèle retrouve ;
# - **F1** : moyenne harmonique des deux (elle est basse dès que l'une des deux est basse) ;
# - **macro-F1** : moyenne simple des F1 des 5 classes. Chaque classe compte autant, même rare. C'est la métrique
#   principale ici : l'exactitude (part de bonnes réponses) serait trompeuse, car répondre « refus » à tout donnerait
#   déjà 70 % d'exactitude.

# %%
truth = [r["label"] for r in real]
rule_predictions = [rules.predict(r["subject"], r["text"]) for r in real]
rules_report = report(truth, rule_predictions)
always_refus = report(truth, ["refus"] * len(truth))
print(f"Règles : macro-F1 = {rules_report['macro_f1']:.2f}, exactitude = {rules_report['accuracy']:.2f}")
print(f"Répondre « refus » à tout : macro-F1 = {always_refus['macro_f1']:.2f}, exactitude = {always_refus['accuracy']:.2f}")

# %% [markdown]
# ## 4. Le modèle : TF-IDF + régression logistique
#
# **TF-IDF** transforme un texte en une liste de nombres, un par mot (ou groupe de mots) du vocabulaire :
# - *TF* (fréquence du terme) : combien de fois le mot apparaît dans ce texte ;
# - *IDF* (fréquence inverse dans les documents) : un mot présent partout (« bonjour ») pèse peu, un mot rare et
#   distinctif (« disponibilités ») pèse beaucoup.
#
# Deux vocabulaires sont combinés : les **mots et paires de mots** (« pas de stage », « bien reçu ») et des
# **morceaux de 3 à 5 lettres** (robustes aux fautes de frappe et aux terminaisons).
#
# La **régression logistique** apprend un poids par mot et par classe, puis donne une probabilité pour chaque
# classe. Option `class_weight="balanced"` : une erreur sur une classe rare coûte plus cher, sinon le modèle
# répondrait « refus » à tout. Le réglage `C` (force de la régularisation : plus `C` est petit, plus le modèle est
# prudent, ce qui limite le **surapprentissage**) est choisi sur le pli de validation, jamais sur le pli de test.
#
# **Trois expériences** pour comprendre d'où vient le gain :
# 1. entraîné sur le **synthétique seul**, testé sur le réel : le texte d'IA suffit-il ?
# 2. entraîné sur le **réel seul** (les autres plis) ;
# 3. entraîné sur **synthétique + réel** : le modèle retenu.

# %%
experiments = {name: cross_validate(real, synthetic, folds, name) for name in ("synthetique", "reel", "synthetique+reel")}

rows = [
    {
        "modèle": "Règles actuelles",
        "macro-F1": rules_report["macro_f1"],
        "IC 95 %": bootstrap_macro_f1(truth, rule_predictions),
        "exactitude": rules_report["accuracy"],
    }
]
for name, cv in experiments.items():
    r = report(cv.truth, cv.predicted)
    rows.append(
        {
            "modèle": f"TF-IDF, entraîné sur {name}",
            "macro-F1": r["macro_f1"],
            "IC 95 %": bootstrap_macro_f1(cv.truth, cv.predicted),
            "exactitude": r["accuracy"],
        }
    )
results = pd.DataFrame(rows)
results["IC 95 %"] = results["IC 95 %"].map(lambda ci: f"{ci[0]:.2f} – {ci[1]:.2f}")
WITHOUT_INTERVIEW = [label for label in LABELS if label != "entretien"]
results["macro-F1 sans entretien"] = [report(truth, rule_predictions, WITHOUT_INTERVIEW)["macro_f1"]] + [
    report(cv.truth, cv.predicted, WITHOUT_INTERVIEW)["macro_f1"] for cv in experiments.values()
]
display(results.round(2))  # noqa: F821

# %% [markdown]
# **Lecture** :
# - les règles font mieux que « refus à tout » (0,27 contre 0,16, intervalles disjoints), mais restent basses : elles
#   ne connaissent ni l'entretien ni l'intérêt. **Elles sont évaluées ici sur l'objet seul** : dans StagePilot, les
#   réponses automatiques sont aussi reconnues par leurs en-têtes (`Auto-Submitted`…), que l'extraction de 2026 n'a pas
#   gardés. Leur rappel sur `auto_reply` est donc sous-estimé ; en production, ces règles d'en-têtes passent avant le
#   modèle ;
# - **le synthétique seul ne suffit pas** : le modèle rate toutes les vraies réponses automatiques, qui sont surtout
#   des invitations de filtres anti-spam (qui demandent de cliquer pour prouver qu'on est humain), un genre absent
#   du synthétique.
#   C'est l'écart entre texte d'IA et vrais mails, mesuré ;
# - **le réel seul ne suffit pas non plus** : trop peu d'exemples des classes rares, le modèle ne les prédit jamais ;
# - **la combinaison des deux est nettement meilleure**. Mais l'**intervalle de confiance** (obtenu par *bootstrap* :
#   on recalcule le score sur 2 000 tirages au hasard, avec remise, des 87 réponses, en gardant le nombre de
#   réponses de chaque classe) est large : avec si peu de
#   données, le chiffre exact est incertain. Il faut retenir l'ordre de grandeur, pas la deuxième décimale.
#   L'incertitude sur `entretien` est même sous-estimée : son unique exemple est repris dans chaque tirage (calcul
#   plus bas : s'il était raté, le macro-F1 changerait plus que la largeur de l'intervalle) ;
# - la colonne **sans entretien** (macro-F1 sur les 4 autres classes) retire ce seul exemple du calcul : c'est la
#   comparaison la plus fiable entre les modèles.

# %% [markdown]
# ## 5. Le modèle retenu en détail

# %%
main = experiments["synthetique+reel"]
main_report = report(main.truth, main.predicted)
display(pd.DataFrame(main_report["par_classe"]).T.round(2))  # noqa: F821
missed_interview = [p if t != "entretien" else "autre" for t, p in zip(main.truth, main.predicted, strict=True)]
print(f"si l'unique entretien était raté : macro-F1 = {report(main.truth, missed_interview)['macro_f1']:.2f} "
      f"(au lieu de {main_report['macro_f1']:.2f})")

matrix = np.array(confusion(main.truth, main.predicted))
fig, ax = plt.subplots(figsize=(5, 4))
ax.imshow(matrix, cmap="Blues")
ax.set_xticks(range(len(LABELS)), LABELS, rotation=45, ha="right")
ax.set_yticks(range(len(LABELS)), LABELS)
ax.set_xlabel("classe prédite")
ax.set_ylabel("vraie classe")
for i in range(len(LABELS)):
    for j in range(len(LABELS)):
        ax.text(j, i, matrix[i, j], ha="center", va="center", color="white" if matrix[i, j] > matrix.max() / 2 else "black")
ax.set_title("Matrice de confusion (prédictions hors pli)")
plt.tight_layout()
plt.show()

# %% [markdown]
# **Lire la matrice** : chaque ligne est une vraie classe, chaque colonne une classe prédite ; la diagonale compte
# les bonnes réponses, chaque case hors diagonale une confusion précise (par exemple, ligne `positive`, colonne
# `autre` : des réponses positives prises pour « autre »). Ici, presque tout se joue sur la ligne `refus` (bien
# reconnue) ; les confusions sont entre `positive`, `autre` et `refus`, et des `auto_reply` pris pour `autre`.
#
# **Attention à la classe `entretien`** : son F1 repose sur **une seule** vraie réponse. Il peut valoir 0 ou 1 selon
# ce seul exemple ; il ne dit rien de la capacité du modèle à reconnaître un entretien. Même prudence pour `positive`
# (5 exemples) et `autre` (6).

# %% [markdown]
# ## 6. Analyse des erreurs
#
# Le texte réel est masqué ici ; voici les erreurs (identifiant, vraie classe, classe prédite, probabilité), puis
# leur lecture, faite en local sur les textes anonymisés.

# %%
by_id = {r["id"]: r for r in real}
errors = [
    {**by_id[i], "prédit": p, "probabilité": round(prob, 2)}
    for i, t, p, prob in zip(main.ids, main.truth, main.predicted, main.probability, strict=True)
    if t != p
]
display(pd.DataFrame(show_examples(errors, columns=("id", "label", "prédit", "probabilité"))))  # noqa: F821
right = [p for t, p, prob in zip(main.truth, main.predicted, main.probability, strict=True) if t == p for p in [prob]]
wrong = [e["probabilité"] for e in errors]
print(f"{len(errors)} erreurs sur {len(real)}")
print(f"probabilité médiane : {np.median(right):.2f} quand le modèle a raison, {np.median(wrong) if wrong else float('nan'):.2f} quand il se trompe")

# %% [markdown]
# **Lecture des erreurs** (sur les textes anonymisés, en local) — cinq familles, plus deux erreurs isolées (une
# redirection prise pour un intérêt, un message automatique très court pris pour un intérêt). Les exemples entre
# guillemets sont **inventés** pour illustrer chaque famille (le vrai texte n'est pas publié) :
#
# 1. **Invitations de filtres anti-spam** (« Votre message est en attente : confirmez que vous êtes humain ») →
#    prédites `autre`. Depuis que les copies presque identiques sont toutes
#    du même côté du découpage, le modèle doit reconnaître ce genre sans en avoir vu de copie : il y arrive moins bien.
# 2. **Accusés de réception qui préviennent qu'un silence vaudra refus** (« Sans nouvelles de notre part d'ici un
#    mois, votre demande ne sera pas retenue ») → prédits `refus`. Le vocabulaire du refus
#    est là, mais rien n'est encore décidé.
# 3. **Redirections polies vers un site de recrutement** (« Merci de passer par notre portail emploi ») → prédites
#    `refus` : même ton qu'un refus poli, mais il n'y
#    a pas de décision.
# 4. **Les 5 vraies réponses `positive` sont toutes ratées** (« votre candidature a été transmise à… », échanges
#    internes, questions de procédure) → prédites `autre` ou `refus`. Elles ne ressemblent pas aux réponses
#    positives synthétiques, plus franches (« votre profil nous intéresse ») ; et la frontière `positive` / `autre`
#    est la plus floue du guide : une partie de l'erreur vient de l'étiquette elle-même. Et le découpage (plus haut)
#    laisse presque aucune vraie `positive` à l'entraînement quand ces réponses sont testées.
# 5. **Refus informels** (« Pas de place chez nous pour l'instant, bon courage ! »), sans formule toute faite (tutoiement, humour, « nous n'avons pas de besoin ») → prédits
#    `autre`. Le synthétique, plus formel, en contient peu.
#
# **Les erreurs ont en général une probabilité plus basse que les bonnes réponses** (médianes ci-dessus). C'est la
# propriété la plus utile pour la mise en production : sous un seuil, la réponse sera marquée « à vérifier » au lieu
# d'être classée. Mais ce n'est pas vrai pour toutes : une partie des erreurs a une probabilité aussi haute que les
# bonnes réponses, et le seuil ne les arrêtera pas (compte exact dans la section 8).

# %% [markdown]
# ## 7. Ce que le modèle regarde
#
# Les mots (et paires de mots) qui pèsent le plus pour chaque classe, dans le modèle entraîné sur toutes les données.
# C'est un avantage de ce modèle simple : on peut lire ce qu'il a appris et vérifier que c'est raisonnable.

# %%
final_c = float(np.median(main.chosen_c))
final_model = train_final(real, synthetic, final_c)
display(pd.DataFrame(top_features(final_model, 8)))  # noqa: F821

# %% [markdown]
# ## 8. Le seuil « à vérifier »
#
# Pour chaque seuil : la **couverture** (part des réponses classées automatiquement, probabilité au-dessus du seuil)
# et l'**exactitude** sur ces réponses-là. Plus le seuil est haut, moins le modèle se trompe, mais plus il y a de
# réponses à vérifier à la main. On choisit le seuil le plus bas qui atteint 90 % d'exactitude.
#
# Remarque : les probabilités de ce modèle sont **basses en général** (5 classes, régularisation forte, synthétique
# équilibré alors que la réalité ne l'est pas). Elles servent à *classer* les réponses de la plus sûre à la moins
# sûre ; ce ne sont pas des probabilités au sens strict (le modèle n'est pas *calibré*).
#
# Deux réserves :
# - le seuil est choisi sur les mêmes prédictions hors pli que celles qui servent à l'évaluer, donc la couverture et
#   l'exactitude annoncées sont un peu optimistes ;
# - ces prédictions viennent de 5 modèles dont le réglage `C` diffère d'un pli à l'autre, alors que le modèle de
#   production n'en a qu'un (la médiane) : ses probabilités n'ont pas exactement la même échelle. Les corrections faites dans StagePilot permettront de
# le revérifier sur des réponses jamais vues.

# %%
correct = [t == p for t, p in zip(main.truth, main.predicted, strict=True)]
curve = coverage_curve(main.probability, correct)
threshold = choose_threshold(curve, target=0.9)
curve_table = pd.DataFrame(curve)
display(curve_table.round(2))  # noqa: F821
curve_table.plot(x="seuil", y=["couverture", "exactitude"], figsize=(6, 3), marker="o", title="Couverture et exactitude selon le seuil")
plt.axvline(threshold, color="grey", linestyle="--")
plt.show()
print(f"Seuil retenu : {threshold} (au-dessous : « à vérifier »)")
passing = [e for e in errors if e["probabilité"] >= threshold]
print(f"{len(passing)} erreurs sur {len(errors)} passent quand même le seuil "
      f"(probabilités {sorted(e['probabilité'] for e in passing)})")

# %% [markdown]
# ## 9. Résultats enregistrés
#
# `reports/baseline.json` garde les chiffres agrégés (aucun texte), relus par le README et par le notebook 02.

# %%
summary = {
    "modele": "TF-IDF (mots 1-2 + lettres 3-5) + régression logistique, class_weight=balanced",
    "protocole": "validation croisée 5 plis stratifiée et groupée (data/splits.json), test sur vraies réponses uniquement",
    "reponses_reelles": len(real),
    "reponses_synthetiques": len(synthetic),
    "experiences": {
        "regles": {
            **rules_report,
            "ic95_macro_f1": bootstrap_macro_f1(truth, rule_predictions),
            "remarque": "objet seul : les en-têtes (Auto-Submitted...) n'ont pas été gardés à l'extraction",
        },
        **{name: {**report(cv.truth, cv.predicted), "ic95_macro_f1": bootstrap_macro_f1(cv.truth, cv.predicted), "C": cv.chosen_c} for name, cv in experiments.items()},
    },
    "retenu": "synthetique+reel",
    "matrice_confusion": {"ordre": list(LABELS), "valeurs": matrix.tolist()},
    "macro_f1_sans_entretien": {
        "regles": report(truth, rule_predictions, WITHOUT_INTERVIEW)["macro_f1"],
        **{name: report(cv.truth, cv.predicted, WITHOUT_INTERVIEW)["macro_f1"] for name, cv in experiments.items()},
    },
    "seuil_a_verifier": threshold,
    "erreurs_au_dessus_du_seuil": len(passing),
    "courbe_seuil": curve,
    "C_final": final_c,
}
REPORTS_DIR.mkdir(exist_ok=True)
(REPORTS_DIR / "baseline.json").write_text(json.dumps(summary, indent=1, ensure_ascii=False) + "\n", encoding="utf-8")
print("reports/baseline.json écrit")

# %% [markdown]
# ## 10. Conclusion
#
# - Le modèle TF-IDF + régression logistique, entraîné sur synthétique + réel, fait **mieux que les règles** actuelles,
#   y compris **sans la classe `entretien`** (colonne dédiée : c'est le chiffre le plus fiable). Le macro-F1 sur les
#   5 classes, lui, doit une grande part de son avance à **un seul** entretien bien classé.
# - **Une première version du découpage surestimait le score** (macro-F1 de 0,69 au lieu de 0,61) : des copies
#   presque identiques d'un même message automatique se retrouvaient en entraînement et en test. Le regroupement des
#   textes presque identiques a corrigé cette fuite ; c'est le chiffre corrigé qui est retenu.
# - **Il ne reconnaît pas encore les vraies réponses `positive`** : c'est sa principale faiblesse.
# - Le synthétique est **utile en complément, pas seul** : il apporte les classes rares, le réel apporte le vrai style.
# - Les chiffres sont **incertains** (intervalle de confiance large) et les classes `entretien` et `positive` ont trop
#   peu d'exemples réels pour être évaluées sérieusement. La priorité pour progresser : **plus de vraies réponses
#   étiquetées** (chaque correction faite dans StagePilot en ajoute une), avant un modèle plus gros.
# - Prochaine étape : CamemBERT (notebook 02), sur le même découpage.
