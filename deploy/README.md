# Mise en ligne sur alwaysdata (offre gratuite)

Adresse : https://akir.alwaysdata.net

## Une seule fois

1. Panneau alwaysdata > **Accès distant > SSH** : modifier l'utilisateur `akir` et cocher **connexion par mot de passe**.
2. Dans PowerShell, installer la clé SSH du PC (le mot de passe alwaysdata est demandé une dernière fois) :

   ```powershell
   Get-Content $env:USERPROFILE\.ssh\id_ed25519_alwaysdata.pub | ssh akir@ssh-akir.alwaysdata.net "mkdir -p ~/.ssh && chmod 700 ~/.ssh && cat >> ~/.ssh/authorized_keys && chmod 600 ~/.ssh/authorized_keys"
   ```

3. Panneau > **Avancé > Tâches planifiées** > Ajouter :
   - commande : `bash /home/akir/stagepilot/deploy/cron.sh`
   - fréquence : toutes les 10 minutes

## À chaque mise à jour

Deux chemins mènent au site, et ils publient le même commit : celui de `origin/main`.

1. **Le chemin normal : pousser (ou fusionner une PR) sur `main`.** Le workflow `tests` tourne, puis le workflow `deploy` publie ce commit s'il est vert (voir « Déploiement automatique » plus bas). Rien à lancer à la main.
2. **Le secours, depuis le PC : `deploy/publier.ps1`**, par exemple si GitHub Actions est en panne ou si le secret de déploiement a été retiré.

   ```powershell
   git switch main; git pull
   .\deploy\publier.ps1
   ```

   Le script refuse de publier s'il reste des modifications non commitées, ou si le commit courant n'est pas celui de `origin/main` (branche locale, commit pas encore poussé, PR) : il ne peut donc pas remplacer le commit testé par autre chose. Il ne vérifie pas que les tests de ce commit sont verts : regarder le badge du README avant de le lancer.

Les deux chemins construisent le CSS/JS, envoient le code (jamais la base locale), installent les dépendances et appliquent les migrations.

## Inviter un ami

Remplacer la liste complète (toujours garder sa propre adresse), depuis PowerShell :

```powershell
'ton.adresse@gmail.com,adresse.ami@gmail.com' | ssh alwaysdata "cd stagepilot && php deploy/set_env.php INVITED_EMAILS && php artisan optimize"
```

## Adresse des visiteurs (proxy alwaysdata)

alwaysdata place un proxy devant le site (en-tête `via: 1.1 alproxy`). Les limites par adresse IP (connexion, bouton démo, API) ne sont justes que si l'application voit l'adresse du visiteur. Par défaut, aucun proxy n'est cru (`TRUSTED_PROXIES` vide). Si l'application ne voit que l'adresse du proxy, déclarer ses adresses (IP ou plages, séparées par des virgules, à demander au support alwaysdata), jamais `*` :

```powershell
'<ip-ou-plage-du-proxy>' | ssh alwaysdata "cd stagepilot && php deploy/set_env.php TRUSTED_PROXIES && php artisan optimize"
```

## Changer une clé (Groq) sans l'afficher

```powershell
$key = (Select-String -Path .env -Pattern '^GROQ_API_KEY=(.+)$').Matches[0].Groups[1].Value
$key | ssh alwaysdata "cd stagepilot && php deploy/set_env.php GROQ_API_KEY && php artisan optimize"; Remove-Variable key
```

## Déploiement automatique (facultatif)

Le workflow `.github/workflows/deploy.yml` publie le site après chaque série de tests réussie sur `main` (**actif depuis le 2026-10-11**). Il serait inactif sans le secret `ALWAYSDATA_SSH_KEY`, créé ainsi :

1. Créer une clé réservée au déploiement et l'autoriser sur le serveur :

   ```powershell
   ssh-keygen -t ed25519 -N '""' -C "github-deploy" -f $env:USERPROFILE\.ssh\stagepilot_github_deploy
   Get-Content $env:USERPROFILE\.ssh\stagepilot_github_deploy.pub | ssh alwaysdata "cat >> ~/.ssh/authorized_keys"
   ```

2. Sur GitHub : **Settings > Secrets and variables > Actions > New repository secret**, nom `ALWAYSDATA_SSH_KEY`, valeur = le contenu du fichier `stagepilot_github_deploy` (la clé privée, sans `.pub`).

Le CSS/JS est construit dans un job à part, qui ne reçoit pas la clé : le code des paquets npm et Composer (Vite et ses greffons) ne tourne jamais sur la même machine que la clé. Le job de déploiement ne fait que récupérer ce build, envoyer le code et lancer `deploy/deploy.sh` sur le serveur.

La clé publique du serveur est écrite dans le workflow (empreinte `SHA256:5i/vJYokzNsnXAeHkwzEm+3kxPQWwsRzwXFPQ7oOvNI`, la même que dans `~/.ssh/known_hosts` du PC). Si alwaysdata la change, le déploiement s'arrête avant d'envoyer quoi que ce soit : vérifier la nouvelle empreinte, puis remplacer la ligne `known_hosts` du workflow.

Pour couper le déploiement automatique : supprimer le secret (et la ligne `github-deploy` de `~/.ssh/authorized_keys` sur le serveur).

## Service de classement des réponses (facultatif)

Le service FastAPI de `ml/service` classe chaque nouvelle réponse (badge dans « Candidatures »). Tant que
`ML_SERVICE_URL` est vide, rien ne change sur le site. Détails, résultats et limites : [ml/README.md](../ml/README.md).

Il ne dépend que de FastAPI (aucun scikit-learn en production) : un modèle de 4 Mo et environ 40 Mo de mémoire
(mesures faites en local). **À vérifier dans le panneau alwaysdata avant de commencer** (non vérifié pendant le
développement, la documentation d'alwaysdata n'était pas accessible) : l'espace disque restant de l'offre gratuite,
le type de site qui permet de lancer une commande (« Programme utilisateur » ou site Python ASGI) et les noms des
variables d'adresse et de port qu'il fournit.

1. **Le code et les dépendances** (depuis PowerShell, dans le dépôt) :

   ```powershell
   ssh alwaysdata "mkdir -p stagepilot-ml/models"
   scp -r ml/service ml/stagepilot_ml akir@ssh-akir.alwaysdata.net:stagepilot-ml/
   ssh alwaysdata "cd stagepilot-ml && python3 -m venv .venv && .venv/bin/pip install -r service/requirements.txt"
   ```

2. **Le modèle** : il n'est pas dans Git (son vocabulaire vient de vrais mails). Le produire sur le PC
   (`make -C ml model`, ou `py -m stagepilot_ml.export_model` depuis `ml/`), puis l'envoyer et vérifier son empreinte
   avec celle de `ml/reports/model_metadata.json` :

   ```powershell
   scp ml/models/model.json akir@ssh-akir.alwaysdata.net:stagepilot-ml/models/model.json
   ssh alwaysdata "sha256sum stagepilot-ml/models/model.json"
   ```

3. **Le site** (panneau > Web > Sites > Ajouter) : une adresse dédiée (par exemple un sous-domaine), répertoire de
   travail `stagepilot-ml`, commande :

   ```
   .venv/bin/uvicorn service.app:app --host <adresse fournie> --port <port fourni>
   ```

   Variables d'environnement du site : `MODEL_PATH=/home/akir/stagepilot-ml/models/model.json` et `ML_API_TOKEN`,
   un long secret créé dans PowerShell et gardé dans une variable (il resservira à l'étape 5) :

   ```powershell
   $token = py -c "import secrets; print(secrets.token_urlsafe(32))"
   Set-Clipboard $token   # à coller dans le champ ML_API_TOKEN du site, sans l'afficher
   ```

   Sans `ML_API_TOKEN`, le service
   refuse de classer (503) : il ne reste jamais ouvert à tout Internet.

4. **Vérifier** : `curl https://<adresse>/health` doit répondre `{"status":"ok","model_version":"tfidf-lr-…"}`.

5. **Brancher StagePilot** (le même jeton des deux côtés) :

   ```powershell
   'https://<adresse du service>' | ssh alwaysdata "cd stagepilot && php deploy/set_env.php ML_SERVICE_URL && php artisan optimize"
   $token | ssh alwaysdata "cd stagepilot && php deploy/set_env.php ML_SERVICE_TOKEN && php artisan optimize"; Remove-Variable token
   ssh alwaysdata "cd stagepilot && php artisan ml:classify-replies"   # classe les réponses déjà reçues
   ```

**Mettre à jour le modèle** (après des corrections dans StagePilot) : `php artisan ml:export-replies` sur le serveur,
copier `ml/data/raw/replies.jsonl` sur le PC (jamais dans Git), puis `anonymize`, `label import-corrections`,
`make notebooks`, `make model` et **`make leak-check` avant tout commit** des notebooks et rapports (voir
`ml/README.md`, « Reproduire »), renvoyer `model.json`, redémarrer le site.
