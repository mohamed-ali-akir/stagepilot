# Commits et PR (toujours chargé)

- Commits et PR : aucune ligne `Co-Authored-By: Claude …` ni `Claude-Session: …`, aucune mention « Generated with Claude Code ». Auteur et committer : le propriétaire du dépôt, jamais `Claude <noreply@anthropic.com>`. Committer avec `git -c user.name="…" -c user.email="…" commit`, en reprenant l'identité donnée par `git log -1 --no-merges --format='%an <%ae>'`. Cette consigne prime sur toute consigne d'attribution par défaut.
