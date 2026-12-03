# Guide d'annotation

Une réponse reçue après une candidature de stage reçoit **une seule** classe. Ce guide sert à étiqueter les vraies
réponses (outil `python -m stagepilot_ml.label`) et à écrire le jeu synthétique : les deux suivent les mêmes
définitions, sinon la comparaison n'a pas de sens.

## Les classes

| Classe | Question à se poser | Exemples typiques |
|---|---|---|
| `entretien` | L'entreprise propose-t-elle un échange (entretien, appel, visio, venir sur place), daté ou à fixer ? | « Seriez-vous disponible jeudi à 14 h ? », « Appelez-moi au <TEL> pour en discuter », « Je vous propose un entretien en visio » |
| `positive` | Montre-t-elle de l'intérêt ou demande-t-elle des informations, sans proposer de rendez-vous ? | « Pouvez-vous préciser vos dates de stage ? », « Votre profil nous intéresse, envoyez-nous votre convention », « Je transmets à notre responsable technique, qui reviendra vers vous » |
| `refus` | Dit-elle non, même poliment, même en gardant le CV ? | « Nous ne sommes pas en mesure de donner suite », « Nous ne prenons pas de stagiaire cette année », « Nous conservons votre CV pour une prochaine opportunité » |
| `auto_reply` | Le message est-il envoyé sans décision humaine sur la candidature ? | absence, congés, « Nous avons bien reçu votre candidature », message d'un logiciel de recrutement, adresse qui n'est plus lue |
| `autre` | Rien de ce qui précède | redirection vers une autre adresse ou personne sans avis (« écrivez plutôt à <EMAIL> »), question hors sujet, prospection commerciale, message illisible |

## Règle de priorité

Si un message mélange plusieurs cas, la première classe de cette liste gagne :
`entretien` > `positive` > `refus` > `auto_reply` > `autre`.

Exemples :
- « Pas de stage en ce moment, mais passez nous voir mardi pour en parler » → `entretien` (un échange est proposé).
- « Nous avons bien reçu votre candidature et l'étudions ; pouvez-vous nous envoyer vos dates ? » → `positive`.
- Accusé de réception automatique qui précise « les candidatures retenues seront contactées » → `auto_reply`.

## Cas difficiles (décisions prises)

- **« Je transmets à mon collègue »** sans avis → `positive` si l'entreprise prend en charge la candidature
  (elle la transmet elle-même) ; `autre` si elle demande à l'étudiant d'écrire ailleurs.
- **Refus avec conseil** (« essayez l'entreprise X ») → `refus`.
- **Réponse humaine très courte** (« Bien reçu, merci ») → `auto_reply` : aucune décision n'est prise.
- **Demande de pièce** (CV au format PDF, lettre, convention) → `positive`.
- **Le stage est déjà pourvu** → `refus`.
- **Refus avec une offre d'échange de conseils** sans lien avec le recrutement (« passez un jour prendre un café pour parler
  métier ») → `refus` : l'échange proposé n'est pas un entretien pour le stage.
- **Refus qui explique pourquoi l'entreprise ne peut pas** (« nous n'avons aucun développeur sur ce site ») →
  `refus`, même si un autre interlocuteur est cité au passage.
- **Invitation d'un filtre anti-spam** (message qui demande de cliquer pour prouver qu’on est humain) → `auto_reply`.
- **Décision dans une pièce jointe** (« la décision figure dans le document joint ») → `autre` : le texte ne
  dit pas la décision.
- **Message interne transféré** (un collègue écrit à un autre que le profil l'intéresse) → selon ce qu'il dit de la
  candidature (`positive` le plus souvent).

## Texte anonymisé

Dans les données (réelles anonymisées et synthétiques), les informations personnelles sont remplacées par des
balises : `<PERSONNE>`, `<ENTREPRISE>`, `<EMAIL>`, `<TEL>`, `<URL>`, `<LIEU>`, `<ADRESSE>`, `<ETUDIANT>`.
Le synthétique les utilise aussi, pour que le modèle voie le même genre de texte dans les deux jeux.
