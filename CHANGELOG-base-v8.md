# Codex — mise à jour de base v8 (sans licence)

S'applique par-dessus le Codex d'origine. Remplace `codex-base-v7.zip` (et la v6) : tout ce qu'elles apportaient est inclus. Aucune migration à lancer : les nouvelles tables se créent toutes seules à la première utilisation.

## Nouveau en v8 : connexion en deux écrans, appareil de confiance, passkeys (même principe que Hubble)

**Pourquoi on se reconnectait trop souvent.** L'ancien « se souvenir de moi » n'avait qu'un seul jeton par compte : se connecter depuis un autre navigateur, ou se déconnecter, annulait celui des autres appareils. Il est remplacé par un vrai système d'appareils de confiance.

**Deux écrans de connexion**
- **Écran 1** : nom d'utilisateur + mot de passe (plus de champ de code). Case « Faire confiance à cet appareil ». Si au moins une passkey existe, un bouton « Se connecter avec une passkey » (sans mot de passe ni code) apparaît en dessous.
- **Écran 2** (`login-mfa.php`) : l'authentification forte — **passkey ou code TOTP**. Dix minutes pour la donner ; cinq essais ratés renvoient à l'écran 1. Les échecs comptent dans le verrouillage par IP habituel.
- Un compte sans second facteur (ni TOTP, ni passkey) et sans MFA imposé se connecte comme avant, en un seul écran.

**Appareils de confiance**
- Sur un appareil de confiance, **Codex s'ouvre sans mot de passe ni code : 30 jours glissants, 90 jours au maximum** (puis tout est redemandé). La session expirée se rouvre toute seule.
- Le cookie `codex_td` contient un jeton de 256 bits renouvelé à chaque utilisation (la base ne garde que son empreinte). Un changement de **famille de navigateur ou de système** (Chrome/macOS → Firefox/Windows) révoque l'appareil ; une simple mise à jour de version ne déclenche rien.
- **Se déconnecter oublie l'appareil.** Un **changement de mot de passe** révoque tous les appareils du compte. Le Premium (« Réinitialiser le MFA ») révoque aussi appareils et passkeys du compte.
- L'ancien cookie « se souvenir de moi » est converti une dernière fois en appareil de confiance : vous restez connecté là où vous l'étiez.
- Gestion dans **Mon compte → Appareils de confiance** : liste, « cet appareil », révoquer un appareil ou tous.

**Passkeys (WebAuthn)** — Touch ID, Face ID, Windows Hello, YubiKey…
- Mon compte → **Passkeys** : ajouter (nom au choix), supprimer ; 10 au plus par compte.
- Vérification de l'utilisateur obligatoire (empreinte, visage ou code), clé résidente (aucun identifiant à saisir), attestation « none », ES256 / EdDSA / RS256, contrôle du compteur de signatures (clé clonée refusée), du domaine, de l'origine et du défi (usage unique, 5 minutes).
- **HTTPS et nom de domaine obligatoires** : une passkey est liée au domaine par lequel vous ouvrez Codex (en-tête `Host` transmis par le reverse proxy, comme pour le cookie sécurisé). Elle ne marche pas sur une adresse IP ni sur un autre nom ; les boutons sont alors masqués. Réglage facultatif `webauthn_rp_id` (table `settings`) pour forcer le domaine.

**Confirmation des actions sensibles (« Confirme que c'est bien toi »)**
- Une session ouverte **par le seul cookie d'appareil de confiance** peut lire, mais n'est pas « forte ». Sont réservés à une session forte (mot de passe ou passkey donné depuis moins de 30 minutes, fenêtre glissante tant qu'on s'en sert) : **toute l'API d'administration**, le changement de mot de passe et de MFA, l'ajout/suppression de passkeys, la révocation d'appareils.
- Dans ce cas, une fenêtre demande le **mot de passe ou la passkey**, puis la requête reprend toute seule (aucune page à recharger). Le jeton de synchronisation et le jeton de sauvegarde ne sont pas concernés.
- La lecture de la bibliothèque (comptes lecteurs) ne demande jamais de confirmation.

**Fichiers** : `src/Auth.php`, `src/AuthApi.php`, `src/AuthStore.php`, `src/Cbor.php`, `src/Passkeys.php`, `src/TrustedDevices.php`, `src/WebAuthn.php` (nouveaux sauf Auth), `public/login.php`, `public/login-mfa.php` (nouveau), `public/js/security.js` (nouveau), `public/admin.php`, `public/library.php`, `public/item.php`, `public/api/index.php`, traductions (577 clés FR/EN).
Nouvelles tables (créées à la volée) : `trusted_devices`, `webauthn_credentials`.

**Limites** : pas de codes de secours (non demandé) ; une passkey ne déverrouille rien d'autre qu'une connexion (Codex ne chiffre rien) ; **l'administrateur qui perd son appareil et son application TOTP** passe par un autre administrateur (Premium : « Réinitialiser le MFA », qui efface aussi ses passkeys).

**Ordre d'installation** : base v8, puis `codex-premium-v8.1.zip` si vous l'utilisez (le Premium plus ancien écraserait `admin.php`, `item.php`, `api/index.php` et les traductions, et ferait disparaître la nouvelle connexion).

# Rappel — contenu de la v7

S'applique par-dessus le Codex d'origine. Remplace `codex-base-v6.zip` (tout ce que la v6 apportait est inclus). Aucune migration, rien à redémarrer.

## Nouveau en v7 : recherche améliorée et recherche avancée
**Champ de recherche (partout : administration et lecteur)**
- **Les mots sont cherchés séparément** et tous doivent apparaître, dans n'importe quel ordre : « star wars obscur » trouve « Star Wars – Le côté obscur ».
- **Accents et majuscules ignorés** (« cote » trouve « côté », « oeuvre » trouve « Œuvre », l'apostrophe typographique ’ vaut '). `%` et `_` sont cherchés tels quels.
- Sans précision, la recherche porte sur **titre, série, éditeur et nom de fichier** (la série était déjà cherchée côté administration ; elle l'est maintenant aussi côté lecteur).
- **Guillemets, exclusion, champ** : `"côté obscur"` (phrase exacte), `-poche` ou `-"édition spéciale"` (exclure), `scenariste:morvan`, `-genre:humour`.
  Champs : titre, serie, editeur, fichier (nom ou chemin), scenariste, dessinateur, encreur, coloriste, genre, personnage, tag, resume (les noms anglais — writer, penciller, series… — fonctionnent aussi).
  Un « champ: » inconnu est traité comme du texte ordinaire.

**Administration → Objets → « Recherche avancée »**
- Un panneau avec un champ par critère (texte libre, titre, série, éditeur, scénariste, dessinateur, encreur, coloriste, genre, personnage, tag, résumé, fichier/chemin, « exclure ces mots »), qui s'écrit dans le champ simple sous forme de syntaxe : on voit ce qui est cherché et on peut le corriger à la main.
- Filtres : format (CBZ, CBR, PDF, EPUB), type, **seulement les fiches sans couverture / sans série / sans numéro / sans résumé**.
- Tri : nom de fichier, titre, numéro, ajouts récents. Boutons Rechercher, Réinitialiser, Copier la recherche. Entrée lance la recherche ; une aide repliable rappelle la syntaxe.
- Le panneau n'existe que dans l'onglet Objets (le lecteur profite du champ simple amélioré).

**Limites** : l'année et les autres champs ComicInfo (Imprint, StoryArc, Format…) ne sont pas dans la base, donc pas cherchés. Sur ~60 000 fiches, une recherche prend environ une demi-seconde.
Fichiers : `src/SearchQuery.php` (nouveau), `src/Items.php`, `public/api/index.php`, `public/js/admin.js`, `public/css/admin.css`, traductions (522 clés FR/EN).

**Ordre d'installation** : base v7, puis `codex-premium-v7.10.zip` si vous l'utilisez (le Premium v7.9 écraserait `admin.js` et ferait disparaître le panneau).

# Rappel — contenu de la v6

S'applique par-dessus le Codex d'origine. 8 fichiers + un outil. Aucune migration, rien à redémarrer.

## Objets (administration)
- La **série** de chaque fiche s'affiche à côté du titre (« Volume 1 — Nom de la série »).
- La recherche de l'onglet Objets trouve aussi **par nom de série**. La recherche côté lecteur est inchangée.

## Corrections
- **Scanner** : le total d'une synchronisation ne compte plus les fichiers que la bibliothèque refuse (le « 4400 / 5249 » qui n'arrivait jamais au bout).
- **Numéros** : un numéro vide est enregistré comme « aucun numéro » ; un numéro non numérique est refusé avec un message clair au lieu d'être gardé en texte.
- **Fiche (administrateur)** : le bouton de retour ramène à l'administration au lieu de la bibliothèque, que l'administrateur ne parcourt pas.

- **API** : un avertissement PHP n'est plus jamais écrit dans une réponse JSON (il reste dans les journaux).

## Outil
`tools/comicinfo-bulk-edit.py` (Python 3, sans dépendance, hors Codex) : modifie en masse le `ComicInfo.xml` des CBZ d'un répertoire
(`L'intégrale (1991)` / `(1991-1992)` → `1991` / `1991-1992` ; `X (L'Intégrale)` → `X (Intégrale)`). Simulation par défaut, `--apply` pour écrire,
`--backup` pour garder un `.bak`. Ensuite, synchroniser la bibliothèque dans Codex. Ne pas utiliser « Tout extraire ».

## Installation
`unzip -o codex-base-v6.zip -d <dossier de Codex>` côté hôte, puis `chmod -R a+rX src public`.
