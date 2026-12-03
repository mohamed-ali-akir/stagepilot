# Fiche de données

Ce document décrit d'où viennent les données, comment elles ont été transformées, et ce qu'on peut (ou ne peut
pas) en conclure. Il suit l'esprit des *datasheets for datasets* (Gebru et al., 2021).

## 1. Données réelles

### Source

Réponses reçues pendant ma recherche de stage de 2026 (septembre à novembre), envoyée avec le prototype
`stage-bts` : 264 candidatures, 67 relances. La base StagePilot ne contient pas le texte de ces réponses (elle ne
stockait que les en-têtes avant J2), d'où une extraction directe depuis Gmail.

| Étape | Résultat |
|---|---|
| Fils Gmail dont l'objet est celui de la candidature et qui contiennent un message d'une autre personne | 85 |
| Messages gardés (réponses humaines, réponses automatiques, accusés de réception) | 91 |
| *En plus, non comptés ci-dessus* : mails revenus en erreur, ignorés à l'extraction (les règles existantes les traitent déjà sans erreur) | 1 |
| Messages au texte vide (invitations anti-spam reçues en HTML seul), exclus | 4 |
| **Réponses utilisables** | **87** |

**Extraction** : lecture seule de la boîte, faite une fois avec le connecteur Gmail de la session Claude Code, à ma
demande. Pour chaque message, seul le texte écrit par l'expéditeur est gardé ; notre candidature citée en
dessous est coupée (sinon le modèle apprendrait nos propres phrases). Le texte brut est dans `data/raw/`, ignoré par
Git. Une réponse dont l'objet a été changé par l'entreprise n'a pas été trouvée par la recherche : la couverture
n'est pas totale.

### Anonymisation (`stagepilot_ml/anonymize.py`)

Quatre passes, dans cet ordre :

1. **Expressions régulières** : adresses mail (entières, avant tout le reste), URL, téléphones, adresses postales,
   boîtes postales, codes postaux, numéros SIREN, SIRET et TVA.
2. **Dictionnaire** des entités connues, construit à partir de mes propres fichiers (`stagepilot_ml/entities.py`) :
   les 646 entreprises du tableau de suivi qui ont été contactées, leurs contacts, les domaines des adresses mail,
   mon nom. Les noms d'entreprise qui sont aussi des mots courants (« Courant ») sont écartés pour ne pas abîmer
   le texte.
3. **spaCy** (`fr_core_news_md`) : entités nommées (personnes, organisations, lieux), sauf celles faites uniquement
   de mots courants (« Bonne continuation » n'est pas une personne).
4. **Noms propres inconnus** : un mot à majuscule absent du lexique français du lemmatiseur de spaCy (environ
   280 000 formes), sur une ligne de signature, après une salutation ou écrit en capitales.

Les informations retirées sont remplacées par des balises : `<PERSONNE>`, `<ETUDIANT>`, `<ENTREPRISE>`, `<EMAIL>`,
`<TEL>`, `<URL>`, `<LIEU>`, `<ADRESSE>`, `<NUMERO>`. La date est réduite au mois.

**Audit manuel.** Le contrôle automatique (`make leak-check`) ne peut trouver que ce qu'il connaît déjà ; j'ai donc
relu les 91 textes anonymisés.

| Version | Fuites trouvées à la relecture | Sur-anonymisation visible |
|---|---|---|
| 1 (dictionnaire, puis regex, puis spaCy) | 16 des 46 premières réponses relues : noms en capitales dans les signatures, prénoms seuls, début d'adresse mail (le domaine était remplacé avant que la regex des emails ne la voie), numéro de TVA, boîte postale | forte : « Bonne » (continuation), « reçu », « Après » pris pour des personnes ou des lieux |
| 2 (ordre corrigé, mots courants, noms inconnus) | 5 réponses sur 91 : prénom en signature dans un tableau, partie locale d'adresse devant `<mailto:`, nom d'entreprise en capitales après un tiret, téléphone `+ 33 (0)7…`, numéro de rue avec lettre | moyenne : « C’est », « J’ai » (apostrophe typographique) |
| 3 (version actuelle) | 0 trouvée sur les 10 réponses en cause relues ; contrôle automatique à zéro sur les 91 | faible : quelques verbes en début de phrase (« Excusez-nous ») |

Chaque fuite ou sur-anonymisation corrigée a donné un test de non-régression, avec des noms inventés
(`tests/test_anonymize.py`, `tests/test_anonymize_spacy.py`). Une relecture indépendante du code a ensuite ajouté des
formats que personne n'avait encore rencontrés (domaines `.be`/`.ch`/`.dev`, téléphones étrangers, adresses écrites
« prenom [at] societe [dot] fr ») et corrigé une règle qui laissait passer un prénom courant après « Bonjour ». Conclusion honnête :
l'anonymisation automatique n'est pas garantie ; c'est pourquoi **aucune donnée réelle, même anonymisée, n'est
versionnée** (le dépôt est public). Seules des statistiques agrégées le sont.

### Étiquettes (`stagepilot_ml/label.py`)

| Annotateur | Rôle | Réponses |
|---|---|---|
| `tableau_2026` | statut que j'avais mis à l'entreprise dans mon tableau en 2026, donné à la dernière réponse du fil (étiquette faible) | 36 |
| `claude` | pré-étiquetage des textes anonymisés en suivant `docs/guide_annotation.md` | 87 |
| `humain` | moi, avec `python -m stagepilot_ml.label` (prioritaire sur les deux autres) | **à faire** : tant que ce n'est pas fait, les étiquettes retenues sont celles de `claude` |

Répartition retenue : **refus 61, auto_reply 14, autre 6, positive 5, entretien 1**.

Accord `claude` / `tableau_2026` sur les 36 réponses communes : **35 sur 36 (97 %), kappa de Cohen = 0,49**. Le kappa
est bas alors que l'accord est presque parfait : c'est le *paradoxe du kappa*. Quand une classe écrase les autres
(35 refus sur 36), l'accord dû au hasard est déjà très élevé, et une seule différence fait chuter le kappa. Le
désaccord : la règle « stage obtenu → entretien » appliquée au dernier message du fil, qui était en fait une
question de procédure (classé `positive`).

**Limite principale** : 1 seul exemple réel d'`entretien` et 5 de `positive`. Les scores sur ces classes, mesurés
sur de vraies données, ne veulent presque rien dire ; il faut le dire au lieu de le cacher.

## 2. Données synthétiques (`data/synthetic/`)

**Pourquoi** : les vraies réponses sont peu nombreuses et très déséquilibrées (61 refus pour 1 entretien). Un modèle
entraîné seulement sur elles ne verrait presque jamais un entretien.

**Comment** : 300 réponses (60 par classe au départ) écrites par des assistants IA (un par classe, pour varier les styles), à
partir du même guide d'annotation, avec des consignes de variété (type d'entreprise, longueur, registre, fautes,
signature, environ 10 cas limites par classe) et les mêmes balises d'anonymisation que les vraies données. Fichiers
source : `data/synthetic/parts/<classe>.txt` ; construction et contrôles : `python -m stagepilot_ml.synthetic`
(aucune adresse, URL ou téléphone en clair, balises connues seulement, pas de doublon). Une relecture indépendante
des 300 exemples a trouvé 6 exemples dont la classe contredisait le guide (par exemple des refus avec une offre
d'échange de conseils, écrits comme `entretien`) : ils ont été reclassés. Répartition finale : entretien 57,
positive 60, refus 63, auto_reply 61, autre 59.

**Limites** :

- c'est du texte d'IA : plus propre, plus régulier et plus « typique » que les vrais mails (pas de signatures de
  10 lignes, pas de bannières, peu de vraies fautes) ;
- un modèle peut apprendre à reconnaître ce style plutôt que le sens : **le synthétique ne sert donc qu'à
  l'entraînement, jamais à l'évaluation**. Tous les scores annoncés sont mesurés sur de vraies réponses ;
- l'équilibre 60/60/60/60/60 ne reflète pas la réalité (beaucoup plus de refus) : les probabilités du modèle sont à
  recalibrer avant de leur faire confiance.

## 3. Ce qui est versionné

| Chemin | Contenu | Versionné |
|---|---|---|
| `data/raw/` | textes bruts, dictionnaire d'entités | non |
| `data/anonymized/` | textes anonymisés | non |
| `data/labels/` | étiquettes | non |
| `data/synthetic/` | 300 exemples inventés | oui |
| `data/splits.json` | découpage (identifiants hachés et numéro de pli) | oui |
| `reports/` | métriques agrégées | oui |

Un test (`tests/test_socle.py`) échoue si un fichier privé est suivi par Git.
