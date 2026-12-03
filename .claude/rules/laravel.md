---
paths:
  - "app/**"
  - "database/**"
  - "tests/**"
  - "resources/views/**"
  - "routes/**"
  - "config/**"
---
# Conventions Laravel de StagePilot

- La logique métier va dans `app/Services` ; les composants Livewire et les contrôleurs ne font qu'appeler un service.
- Tout appel externe (Gmail, IA, service ML) passe par une interface liée dans `AppServiceProvider`, avec un faux
  dans `tests/Support` : aucun test n'appelle le réseau.
- Commentaires et noms en anglais ; textes affichés, notes et messages en français.
- Chaque requête sur des données d'étudiant part de l'utilisateur connecté (`Auth::user()->jobApplications()`…).
- Une migration doit pouvoir être annulée puis rejouée (la CI le vérifie deux fois).
- PHPStan niveau 7 : annoter les relations et les tableaux (`@return BelongsTo<...>`, `@param list<...>`).
