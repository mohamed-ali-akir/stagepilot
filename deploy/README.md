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
