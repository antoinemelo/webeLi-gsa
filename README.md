# GSA · GÉRER SES ACTIVITÉS

## Essai local

GSA permet de suivre les cotisations, les prestataires, les liquidités et les
dépenses par poste. La synthèse utilise la devise de base du projet.

Sous Linux, prévoir PHP 8.2 ou ultérieur avec PDO SQLite (SQLite 3.35+), mbstring et cURL, Bash et la
commande `curl`. Depuis la racine du projet, exécuter dans un terminal privé

```bash
./server/start.sh
```

1. Ouvrir [GSA en local](http://127.0.0.1:8091/).
2. À la première visite, copier le code d’activation affiché dans le terminal,
   puis saisir l’adresse courriel ou l’identifiant réservé par l’import et choisir
   un mot de passe d’au moins huit caractères. Sans import, saisir une adresse
   courriel. Le code est supprimé après la création du compte. Relancer la commande
   pour le réafficher avant utilisation.
3. Modifier les fichiers de `app/` puis recharger la page. Le serveur utilise
   directement ces fichiers. **Vérifier les mises à jour** consulte GitHub en
   lecture seule, sans envoyer les changements ni installer de code.

`./server/status.sh` affiche l’état du serveur. `./server/stop.sh` arrête
uniquement ce serveur. Si le port est occupé, utiliser par exemple
`export MSA_PORT=8092` dans le même terminal avant ces commandes.

Le serveur écoute uniquement sur cet ordinateur. Pour simuler un téléphone,
utiliser le mode mobile du navigateur. Les données, le code d’activation, les
journaux et les sauvegardes restent dans `storage/`, exclu de Git. Un chemin
absolu défini dans `MSA_STORAGE_DIR` permet de les isoler ailleurs.

## Mes activités

Le logo **GSA** identifie la liste des activités. Dans un projet, utiliser **Mes activités**
dans l’en-tête ou dans le menu du téléphone pour retrouver cette liste.
L’icône du projet ouvre son aperçu. La création et la configuration proposent
un choix rapide et le catalogue illustré de LMS, avec recherche par mot-clé.
La police Phosphor, son catalogue et sa licence sont inclus dans GSA.
S’il y a un seul projet actif, il s’ouvre directement à la connexion.
Rechercher une activité par son nom puis choisir **10**, **20**, **50** ou **Tous**.
Le filtre s’applique à l’onglet sélectionné, **Actives** ou **Archivées**.
À côté du nom de chaque projet, les deux nombres indiquent les fiches actives de
débiteurs et de créanciers, avec les libellés choisis pour ce projet.
Sur téléphone, un personnage précède le nombre de débiteurs et une boutique
celui des créanciers. Par exemple, **17 + 3** correspond à 17 débiteurs et 3 créanciers.

**+ Ajouter** crée un projet avec son seul nom. Le montant par personne
est facultatif et vaut zéro par défaut. Choisir les libellés et les devises
à la création ou dans la configuration du projet. Pour saisir une dépense,
créer d’abord une charge dans **Documents → Budget → crayon → + Poste**.

**Archiver** conserve l’historique en lecture seule. Pour reprendre la saisie,
ouvrir **Archivées** puis choisir **Réactiver** à côté du nom du projet.

## Suivre un projet

Le nom et l’icône du projet ouvrent l’aperçu. Le volet de gauche sur ordinateur
et le bandeau inférieur sur téléphone donnent accès à **Acteurs économiques**,
**Opérations**, **Documents** et **Partage**. Dans **Acteurs économiques**,
les deux onglets reprennent les termes choisis pour les débiteurs et les créanciers.
Sur ordinateur, le crayon se trouve dans l’en-tête. Sur smartphone, il dépasse
du centre du bandeau. Il donne accès aux modifications autorisées pour la vue ouverte.
Sur un devis ou une facture, il ouvre la fiche à modifier. Dans le registre et
l’extrait de compte, il permet de choisir directement la ligne à corriger.
Le bouton **Justificatif** avec un œil ouvre la photo ou le PDF depuis la fiche
ou le formulaire. Le crayon du téléphone conserve sa taille et les quatre icônes
du bandeau restent à la même place quand il apparaît.
Le menu du téléphone regroupe le profil, la déconnexion, la liste des activités
et, selon les droits, la configuration et les mises à jour.

Les montants des tableaux s’affichent au format suisse, par exemple **6'540**
ou **6'540.25**. Les totaux arrondis à l’unité gardent leur précision pour les
calculs, la saisie, les pièces et les remboursements. Les montants peuvent
être saisis avec ou sans apostrophe.

La roue dentée ouvre la **Configuration du projet**.
Le nom, les termes utilisés et les devises se règlent par projet. Les choix
sont Participants (participations), Clients (créances) ou Membres (cotisations)
et Prestataires ou Fournisseurs (dettes). Ils conservent les écritures existantes.

Dans **Aperçu**, une ligne par mouvement affiche le nom ou le libellé et le
montant dans la devise de base. Toucher la ligne pour lire les détails.
La recherche porte sur tout le projet, par nom, libellé, poste, montant, date ou numéro de pièce.
Les mouvements et les listes de personnes et d’entreprises proposent **10, 20,
50 ou Tous**. Le choix est conservé par liste pendant la session. Le total
d’une liste couvre toutes les pages de la recherche.

Pour trier les débiteurs ou les créanciers, sélectionner un titre de colonne.
Le premier clic sur un montant affiche les plus élevés en premier. Un autre
clic inverse le sens du tri. Les montants inconnus restent en fin de liste.
Après une saisie, GSA revient au tableau de départ en conservant la recherche,
le tri et la taille de la page. Si une fiche change de place, GSA retrouve sa page.

## Documents

**Devis** et **Factures** proposent chacun une liste avec les pièces émises
et reçues. Choisir un sens, rechercher ou trier les résultats et toucher
une ligne pour ouvrir la pièce imprimable. **Retour** retrouve le filtre
et la page de la liste.
Chaque ligne indique le tiers, le sens de la pièce, son numéro, son état,
la date et le montant. Le libellé reste consultable dans la fiche et la recherche
le prend en compte. Sur ordinateur et sur téléphone, l’icône du justificatif,
quand il existe, remplace « Facture », « Fact. » ou « Devis ». Le sens reste
visible. Toucher l’icône pour ouvrir directement la pièce jointe.

Dans **Configuration du projet → Factures et devis émis**, renseigner les
coordonnées de l’activité. Le nom de l’émetteur reprend par défaut celui du projet.
Le nom et l’adresse figurent sur les factures et les devis émis. Les factures
indiquent aussi le téléphone et les coordonnées de paiement, par exemple le
bénéficiaire, l’IBAN et la banque. Les champs sont facultatifs. L’impression,
le courriel et le PDF reprennent les valeurs en vigueur au moment de leur
création, y compris lors d’une réimpression. L’export du projet les conserve.

Sur chaque fiche, l’imprimante indique le nombre de demandes d’impression.
Le navigateur signale l’ouverture de la boîte d’impression, même en cas
d’annulation. Consulter la fiche ne modifie pas ce compteur. Pour les pièces
émises, l’arobase indique les courriels acceptés par le serveur de messagerie.
Un échec d’envoi ne compte pas et le compteur ne confirme pas la réception.
Les compteurs commencent à zéro avec cette mise à jour. Ils restent internes
à GSA et suivent la pièce lors du transfert du projet.

Dans **Configuration du projet → Exercice comptable**, choisir les dates de
début et de fin. GSA propose l’année civile en cours. Les dates peuvent
chevaucher deux années. Dans chaque document, **Afficher** permet de changer
la période sans modifier l’exercice du projet. Les deux bornes sont incluses.
Le bilan et les balances de vérifications reprennent les participations initiales
sans date dans le solde d’ouverture, avec leur contrepartie. Elles restent
hors du résultat de la période. Dès qu’une date est saisie, elle détermine
la période de l’écriture. Un lien permet de consulter et de dater ces pièces
dans le journal. Les autres écritures sans date restent exclues des documents
datés. Les extraits et les états des tiers couvrent toujours le projet entier.

- **Budget** permet de gérer et d’imprimer les postes, les prévisions et les montants réalisés.
- **Bilan** cumule les écritures jusqu’à la date choisie, par défaut la fin de l’exercice.
- **Compte de résultat** présente les produits et les charges de la période.
- Le document **Balances de vérifications** présente pour chaque compte le solde antérieur au
  premier jour, les débits et crédits de la période et le solde final.
  Un solde négatif est créditeur.
  Le total des débits égale celui des crédits. Les prévisions et les devis
  sont exclus. Les paiements lettrés soldent les comptes de tiers et les
  paiements sans affectation figurent sur des lignes distinctes.
- **Journal** présente les écritures de la période par date avec leurs comptes débités et crédités. Les postes de budget et les
  devis restent en dehors du livre des écritures.
- **Extrait de compte** permet de choisir les liquidités ou une fiche de tiers.
  Sélectionner une facture, un encaissement ou un versement pour afficher la pièce.
  **Modifier** ouvre le formulaire pour les personnes qui gèrent le projet.
  Le retour et l’enregistrement ramènent à l’extrait sélectionné.
- **État des créances** et **État des dettes** séparent les montants facturés,
  les paiements affectés et les soldes ouverts.

Ce bilan et ce compte de résultat sont des synthèses simplifiées. Les devis
restent hors résultat. Tant que le paiement d’un tiers reste sans affectation,
le bilan le présente séparément. L’extrait du tiers inclut tous ses paiements
dans le solde net. Les remboursements entre personnes restent hors liquidités.

## Plan comptable et composition des documents

Dans **Configuration → Plan comptable**, choisir **+ Compte** pour une saisie guidée.
Le montant du budget est facultatif. Toucher ensuite le nom du compte pour lui
attribuer une prévision. Un tiret dans la colonne Budget indique l’absence de
prévision. Les comptes automatiques représentent notamment les liquidités,
les créances et les dettes du projet. Ils se numérotent dans le volet dédié.

Sous un compte automatique, ouvrir **Attribuer**, choisir un compte compatible
sans écriture ou **+ Nouveau compte**, vérifier **Solde suivi** et enregistrer.
Le nom et le numéro choisis remplacent la ligne automatique dans le plan.
Le journal conserve les écritures existantes. Les **Participations** (ou
**Cotisations** et **Créances** selon le projet) relèvent des revenus.
Les **Versements non affectés** figurent à l’actif, les **Encaissements
non affectés** au passif. Les **Frais pris en charge par le groupe** viennent
en déduction des charges du projet.

Pour retirer un compte inutilisé, toucher son nom, puis **Supprimer le compte**
et **Confirmer la suppression**. Son numéro redevient disponible. Un solde
automatique, une écriture, une fiche de prestataire, un devis, une facture ou
une prévision dans l’une des versions du budget empêche la suppression.

**Modifier en texte** permet de saisir ou d’ouvrir un fichier texte UTF-8,
puis de vérifier les lignes avant de les enregistrer. Exemple de plan

```text
1000 - Liquidité : 500
1010 - Banque
2800 - Capital : 500
6010 - Transport
```

Les **soldes initiaux** se saisissent dans ce même fichier, en devise de base.
Un montant positif débite un actif et crédite un passif. Un montant négatif
inverse le sens. Seuls ces deux types de comptes acceptent un solde initial.
Le plan indique **D** pour débit et **C** pour crédit. Le total des débits
doit égaler le total des crédits au centime près. Si un écart subsiste,
l’enregistrement est refusé et le formulaire conserve le texte à corriger.

Vérifier la date d’ouverture proposée avant d’enregistrer. Une seule écriture
**Soldes initiaux** apparaît dans les opérations et le journal. Pour la
corriger, modifier les montants dans le plan. Son numéro reste identique.
Sans montant, le solde d’un compte est conservé. Inscrire `: 0` pour le retirer.
L’ouverture met à jour le bilan, la balance et, pour les liquidités, l’extrait.
Elle n’enregistre aucun règlement de facture.

Ajouter le numéro devant le tiret d’un poste existant pour le numéroter.
Conserver le numéro pour le renommer. Les lignes absentes du texte restent
en place et les numéros sont uniques par projet. Les nouveaux comptes
utilisent le préfixe de type le plus long. Un compte existant garde son type.
Un nouvel actif nommé Caisse suit les liquidités. Les autres actifs ordinaires
suivent leurs mouvements. Choisir la source dans le formulaire en cas de doute.

Chaque regroupement tient sur une ligne. Exemples de sélections indépendantes

```text
Trésorerie : 1000;1010-1050
Frais : 6000,6010
Actifs circulants : 1000-1200
```

Les deux bornes sont incluses. Un numéro court de un à trois chiffres sert de
préfixe, comme dans Compta.py. Un compte apparaît dans la première rubrique
qui le sélectionne. Dans le budget, seules les rubriques demandées et leurs
comptes entrent dans les tableaux et les totaux. Laisser les rubriques vides
pour afficher tous les postes. Les balances de vérifications, le bilan et le compte de résultat
regroupent les comptes restants sous **Autres comptes**.
Le type conserve le sens et la section. Le budget sépare les familles lorsque
leurs colonnes diffèrent. Les lignes commençant par # sont des commentaires.

Pour personnaliser les rubriques et leur ordre, utiliser **Composer** dans le
budget et le crayon dans les balances, le bilan ou le compte de résultat. Ces deux derniers
permettent aussi de renommer les titres et de déplier chaque sous-total.
**Reprendre la composition du plan** enlève la personnalisation du document.

## Journal et extournes

Ouvrir **Journal ›** sur la page du projet ou **Documents → Journal**.
Chaque projet numérote automatiquement ses écritures à partir de 100000.
Les factures, mouvements, remboursements et écritures manuelles partagent
la même suite de six chiffres. Les lignes d’une même écriture portent le
même numéro. À la première installation, les pièces existantes sont classées
par date, en commençant par celles sans date, puis par type et identifiant.
Les corrections conservent le numéro. Les devis gardent une référence séparée.

Le crayon permet de corriger la date, le libellé et le montant de l’opération.
Dans **Écritures sans date**, activer le crayon pour dater plusieurs pièces.
Cocher les écritures ou utiliser **Tout sélectionner**. Le raccourci
**Participations initiales** sélectionne uniquement les montants de départ.
Saisir la **Date commune** et vérifier le nombre indiqué sur **Appliquer**.
Chaque pièce est datée une seule fois, même si elle occupe plusieurs lignes.
Les comptes affichés sont fixes. Pour une extourne, désactiver le crayon,
choisir **+ Écriture**, saisir le débit et le crédit en sens inverse et
indiquer la date, le montant et le libellé. La référence à une autre écriture
est facultative dans le libellé. Aucune extourne automatique n’est créée.

Les écritures manuelles sont saisies en devise de base. Elles alimentent
le journal, les comptes, les états et les postes concernés. Une ligne de
caisse modifie aussi les liquidités et leur extrait. Une écriture manuelle
ne modifie aucune fiche de tiers, aucun lettrage ni aucun partage de frais.
Pour régler une facture, utiliser l’encaissement ou le versement du tiers.
Les remboursements entre personnes sont identifiés hors projet.

## Budget

Dans **Documents → Budget**, la liste propose les versions du projet.
Les montants sont arrondis à l’unité à l’écran et à l’impression. Les totaux
et les écarts sont calculés au centime avant arrondi.
À l’impression, le titre réunit le nom de la version, la devise de base et
la période. Les colonnes gardent la même position dans chaque rubrique.
Chaque utilisateur retrouve sur l’accueil le dernier budget qu’il a choisi.
Le budget initial sans période conserve toutes les prévisions et toutes les
opérations existantes, y compris celles sans date.

Activer le crayon puis **+ Budget** pour créer une version datée. Décocher
**Reprendre les montants** pour partir de prévisions vides. **Modifier la version**
permet de changer le nom et les dates, ou de confirmer la suppression. Si la
dernière version est supprimée, un budget initial vide est créé.
Les montants d’un poste appartiennent à la version choisie. Son nom, son type et
son numéro de compte sont communs au projet. Les écritures sont conservées.

Dans la fiche d’un poste, choisir un montant pour le corriger ou **+ Ajouter
un montant** pour en saisir un autre. La **Date de saisie** figure dans
**Opérations**. La modifier ne change pas la période couverte. Pour retirer
un montant, sélectionner sa ligne, vider le champ du montant et enregistrer.

Les dates de début et de fin sont incluses. Sans ces dates, le montant couvre
toute la version. Lorsqu’une période ne couvre qu’une partie du montant,
le budget retient sa part au prorata des jours. Une copie du budget conserve
les dates de chaque montant.

En cas de chevauchement, choisir **Additionner** pour cumuler les montants
ou **Remplacer** pour conserver uniquement la part des anciens montants située
en dehors des jours communs. Par exemple, sur 310 prévus pour janvier,
remplacer les 10 jours du 11 au 20 par 50 donne 100 + 50 + 110, soit 260.
Si ni le montant existant ni sa version ne portent de dates, le formulaire
signale que le remplacement s’applique à la totalité du montant.

Un budget daté retient les mouvements et les devis acceptés de sa période.
La date retenue est celle de création pour les devis émis et de réception
pour les devis reçus. Pour un poste lié à un solde, le montant affiché
correspond à sa variation sur la période. Les liquidités de l’accueil
restent celles du projet entier.

Dans la configuration, ouvrir **Types de postes du budget**. Chaque projet possède
neuf types numérotés. Le formulaire et l’onglet **Texte** modifient les mêmes
champs. Le fichier contient neuf lignes dans un ordre stable, par exemple
`1 - Actifs - actif - oui`. Changer un numéro conserve les comptes rattachés.
On peut renommer un type, choisir son fonctionnement
et autoriser des postes négatifs. Les signes indiquent l’effet du débit puis
du crédit. Un poste négatif inverse cet effet.

| N° | Nom par défaut | Fonctionnement |
| --- | --- | --- |
| 1 | Actifs | Actif (+/−) |
| 2 | Passifs | Passif (−/+) |
| 3 | Revenu | Revenu (−/+) |
| 4 | Charge de vente | Charge (+/−) |
| 5 | Salaire | Charge (+/−) |
| 6 | Charge d’exploitation | Charge (+/−) |
| 7 | Charges annexes | Charge (+/−) |
| 8 | Impôts et charges extraordinaires | Charge (+/−) |
| 9 | Clôture et hors comptabilité | Prévisions séparées |

Ouvrir **Documents → Budget** ou toucher **Budget restant** dans l’aperçu.
Avec **crayon → + Poste**, saisir un nom, choisir le type, cocher **Poste négatif** si
nécessaire et saisir un montant positif ou laisser le champ vide. Chaque type regroupe ses postes et
déduit les postes négatifs du total. Le crayon permet de modifier un poste.
Les postes existants sont repris sous le type 6. Même après utilisation, ils
peuvent être renommés et reclassés entre types de même fonctionnement, en
conservant leur signe. Le montant prévu reste modifiable.

- **Revenu** et **Revenu négatif** permettent de suivre les rentrées et les
  réductions de revenus, par exemple un rabais accordé. Pour affecter un
  encaissement de débiteur, choisir le **Poste de revenu** à la saisie ou
  à la modification. Ce choix est facultatif et indépendant du lettrage.
  **Collecté** additionne les encaissements à la date du paiement, en devise
  de base. Pour une facture de 450 réglée à hauteur de 120, le budget indique
  120. Les encaissements sans poste explicite reviennent au poste automatique
  des participations s’il est configuré, même avant lettrage. Les écritures
  manuelles entre le poste et les liquidités comptent pour leur montant net.
  La facturation reste visible dans le journal comptable.
  La colonne **Devis** indique
  séparément le total des devis émis acceptés, en devise de base. Toucher
  son montant pour saisir un devis sur ce poste. Si le crayon est actif,
  le même lien ouvre l’historique des devis du poste.
  En l’absence de poste automatique, le lien sous les revenus permet de
  retrouver les encaissements sans poste.
- **Charge** et **Charge négative** suivent les dépenses et les réductions
  de charges, par exemple un remboursement reçu. Les devis acceptés réservent
  le montant encore à payer. Le solde déduit les dépenses et cette réserve.
- **Actif** et **Actif négatif** regroupent les biens du projet et leurs
  réductions. Pour un poste **Caisse**, choisir **Actif** et **Liquidités
  disponibles**. Avec 1 000 au budget et 450 en caisse, l’écart est de 550.
  Toucher le poste ouvre l’extrait des liquidités. Un autre poste d’actif
  peut suivre les créances ouvertes ou les versements non affectés.
- **Passif** et **Passif négatif** suivent les dettes et leurs réductions.
  Un poste de passif peut reprendre les dettes ouvertes des créanciers
  ou les encaissements non affectés.

Les soldes liés se mettent à jour automatiquement. Chaque solde peut être
suivi par un seul poste dans le projet. Pour les autres postes d’actif ou de
passif, **Mouvements du poste** permet d’enregistrer une entrée ou une sortie
de liquidités, par exemple un emprunt ou son remboursement. Ces mouvements
modifient le bilan et la caisse sans toucher au résultat.

L’écart correspond au budget moins le montant collecté ou le solde actuel.
Le résultat budgété compare les revenus nets prévus aux charges nettes prévues.
Saisir une prévision ne crée aucune écriture. Les postes hors comptabilité
restent séparés et ne déclenchent aucune clôture automatique.

## Ajouter et corriger

Dans les tableaux, toucher un montant pour ajouter une opération. Le crayon
du titre active la correction. Toucher ensuite un montant pour retrouver les
pièces correspondantes dans **Opérations**. Le crayon en marge permet de
renommer une fiche ou de modifier un poste du budget et son montant.
Le crayon du titre donne aussi accès à **+ Ajouter** dans les listes des tiers.
Un paiement, même partiel, bloque le retrait de la fiche. **Retirés**
permet de réactiver une fiche sans perdre ses documents.

Dans la liste des débiteurs, activer le crayon et sélectionner **Encaissé**
pour corriger un paiement ou **Participation**, **Créances** ou **Cotisation**
pour corriger une facture. Une fenêtre ouvre la pièce unique ou permet
de choisir une pièce de la personne. L’enregistrement actualise
le tableau et le total sans perdre la recherche, la page ni la position.
Sans JavaScript, le même lien ouvre la fiche ou la liste filtrée en pleine page.

L’onglet **Opérations**, avant **Documents**, rassemble budget, devis, factures
émises et reçues, encaissements, dépenses, versements, remboursements et écritures
manuelles. Combiner les filtres de type, de tiers et de poste avec un nom,
un numéro de pièce, un libellé, un montant ou une date, puis toucher la loupe.
La liste commence par les opérations les plus récentes. Toucher **Qui**, **Quoi**,
**Quand** ou **Combien** pour trier, puis à nouveau pour inverser le sens.
Pour les factures émises et reçues, **Quand** affiche la date de paiement attendue.
Les factures sans échéance affichent « — » et restent en fin de tri par date.
La date comptable figure dans le détail de la facture et dans le journal comptable.
Le nombre à droite de **10, 20, 50, Tous** indique le total des opérations filtrées.
**Combien** affiche les contre-valeurs arrondies à l’unité, sans code de devise.
Le tri conserve les centimes. Déplier une opération pour lire le montant exact.
Un **é** entouré signale un paiement lettré. Pour les factures émises et
reçues, la pastille est bleue pour une facture ouverte, orange si elle est
échue et verte si elle est réglée. Déplier la ligne pour voir le solde dû.
Une pastille verte marque un devis
accepté, orange un devis en attente et rouge un devis refusé. Une icône de
document signale aux administrateurs un justificatif. La toucher pour consulter
la photo ou parcourir les pages du PDF dans GSA. Sur téléphone, le justificatif
occupe toute la largeur de l’écran et défile verticalement. **Fermer** ou le retour du
téléphone permettent de retrouver la liste. Le lecteur PDF.js est inclus
avec sa licence. GSA prépare le lecteur en arrière-plan sur les pages avec
PDF, sauf si le navigateur signale le mode économie de données. Le fichier
privé est demandé uniquement à l’ouverture. Le dernier aperçu reste en mémoire
dans l’onglet pendant 90 secondes après fermeture. Avant de le réutiliser, GSA
vérifie à nouveau les droits et le contenu du fichier. Pour certaines photos
JPEG volumineuses, l’extension PHP GD permet d’alléger l’aperçu. Le téléchargement
fournit toujours le fichier conservé dans le projet. Le chevron affiche le libellé,
les références des factures liées et les actions disponibles.
Si le nom est tronqué dans **Qui**, il apparaît en entier au-dessus de ces informations.
Avec **Tout le monde**, **+ Nouveau** propose les opérations des débiteurs et des
créanciers. Sélectionner un tiers pour ouvrir directement les formulaires à son nom.
Les anciens favoris ouvrent automatiquement `page=ops` avec leurs filtres.
Le journal comptable imprimable reste dans **Documents**.
Le crayon permet de corriger une opération directement depuis le tableau.
Les dates suivent le format jour.mois.année. Saisir `31.10` pour le 31 octobre
de l’année en cours ou `15` pour le 15 du mois en cours. GSA complète la date
à la sortie du champ, selon le calendrier suisse. Une date initialement absente
peut être ajoutée à un paiement. Conserver sa date et sa devise préserve
le taux d’origine. Changer la date ou la devise recalcule la contre-valeur.

## Fiches et versements

Les fiches de débiteurs et de créanciers ont deux champs sur plusieurs lignes.
**Informations sur les documents** figure sur les extraits des tiers concernés,
dans le journal et sur les états des créances et des dettes. **Notes et
commentaires** reste interne à la fiche. Le chevron sous le nom permet de lire
les informations disponibles. Seuls les administrateurs du projet ont accès
aux notes et à l’adresse courriel de la fiche.

Les listes des débiteurs et des créanciers présentent d’abord le montant **Échu**
le plus élevé. Les fiches dont le **Dû** vaut zéro ou « — » sont masquées.
**Fiches sans montant dû** indique leur nombre et permet de les afficher ou de les
masquer. La recherche inclut toutes les fiches actives. Les totaux portent sur
l’ensemble des résultats filtrés, toutes pages confondues.

Dans **Acteurs économiques**, toucher le nom d’une personne ou d’une entreprise
pour ouvrir sa fiche. Les quatre totaux et les soldes sont en devise de base.
Dans les tableaux, chaque montant conserve sa devise d’origine. Son code apparaît
si elle diffère de la devise de base. Toucher un montant de la synthèse pour
consulter le détail, puis un numéro de pièce ou une date de paiement pour ouvrir
le document. **Fiche récapitulative** ramène à la rubrique consultée.

- **Devisé** regroupe les devis avec un sous-total par statut et par devise. Les devis
  sans cours OFDF disponible restent visibles dans leur devise d’origine et
  sont exclus du total.
- **Facturé** présente les factures émises ou reçues, y compris celles qui sont
  réglées, avec leur montant et leur solde actuel.
- **Encaissé** ou **Versé** présente une ligne par paiement. Le solde correspond
  au total restant sur les factures concernées juste après ce paiement. Un tiret
  indique un paiement sans facture associée. Ouvrir le paiement pour retrouver
  sa répartition. Le calcul reprend les affectations actuelles par ordre de paiement,
  puis par ordre de saisie à date égale. Les paiements sans date sont comptés en premier.
- **Solde dû** ouvre l’échéancier des factures encore ouvertes. Les retards sont
  regroupés par tranches de 1 à 30, 31 à 60, 61 à 90 et plus de 90 jours. Les
  échéances du jour, les échéances futures et les factures sans date d’échéance
  sont présentées séparément.

Dans les deux listes, toucher **Dû** pour préremplir
le solde total ou **Échu** pour la seule partie en retard. Le tiers est alors
fixé et seules ses factures ouvertes sont proposées. Sans facture, le tiret
sous **Dû** ouvre la saisie d’un paiement non affecté. Chez les créanciers,
il est possible de le marquer comme acompte. Pour corriger un versement,
activer le crayon et toucher **Versé**.

## Montants dus et lettrage

Chez les débiteurs, **Encaissé** indique le total des paiements reçus.
La colonne suivante (**Participation**, **Créances** ou **Cotisation** selon
le projet) ouvre **Ajouter une facture**.
Chaque nouvelle facture augmente le montant à recevoir. Les participations,
créances et cotisations initiales figurent déjà parmi les factures.
Pour les corriger, activer le crayon.

Pour supprimer une facture émise ou reçue par erreur, le propriétaire ou
un administrateur du projet ouvre **Documents → Factures**, active le crayon
et sélectionne la facture. Au bas du formulaire, choisir **Supprimer la facture**.
Si un paiement, même partiel, est lié à la facture, ouvrir chaque paiement
indiqué, choisir **Non affecté** et enregistrer. Le paiement reste dans le journal.

Revenir à la facture et vérifier le tiers, le montant et le numéro avant de
choisir **Confirmer la suppression**. La facture et son éventuel justificatif
sont supprimés définitivement. Seul le numéro reste réservé, y compris après
export et réimport du projet. Les copies déjà envoyées restent chez leurs
destinataires.

Pour créer un devis émis, choisir **Opérations → + Nouveau → Devis émis**.
Chez les créanciers, **+ Devis** ouvre la saisie d’un devis reçu.
Le lien sous le titre ouvre l’historique correspondant.
À la création ou à la modification, choisir la **Devise** à côté du montant.
La liste propose les devises activées dans la configuration du projet et conserve
la devise d’un devis existant. Les anciens devis reprennent la devise de base.
Pour un devis reçu, saisir la **Date de réception** au clavier ou avec le calendrier.
Elle est modifiable et sert de date dans **Opérations**, sur la version imprimée
et dans le budget. Les devis reçus existants reprennent leur date de création.
La fiche du devis et la version imprimée conservent le montant d’origine.
Un devis émis ne crée aucune créance et ne modifie ni le montant collecté
ni l’écart. Le champ **Poste de revenu** permet de l’affecter au budget.
Les devis sans affectation suivent le compte automatique des participations
si ce compte est rattaché à un poste. Pour un devis reçu accepté, le budget
et le total du prestataire utilisent la contre-valeur en devise de base.

Pour une **facture reçue**, choisir la **Devise** à côté de **Montant facturé**,
à la création ou en modification. Les anciennes factures s’ouvrent dans la
devise de base du projet. La **Date de réception** détermine le cours OFDF.
L’échéance reste la date à laquelle il faut payer la facture.
La fiche et l’impression indiquent le montant d’origine et, en cas de conversion,
la contre-valeur et la date du cours. Les soldes, le journal et le lettrage des
versements utilisent la devise de base. Une correction du montant conserve le
cours initial si la date de réception et la devise restent inchangées.

Pour imprimer la version enregistrée, suivre **Imprimer** après la sauvegarde
ou depuis la fiche de la pièce. Vérifier le document, puis sélectionner
**Imprimer** pour l’envoyer à l’imprimante ou l’enregistrer en PDF si le
navigateur le permet. Seules les informations publiques du tiers sont reprises.

Pour envoyer une facture ou un devis émis, ouvrir la pièce dans **Documents**
et choisir **Envoyer**. Ce raccourci existe aussi dans les opérations et après
l’enregistrement. Vérifier l’adresse et le montant, personnaliser le message,
puis choisir **Confirmer l’envoi**. Pour corriger l’adresse, modifier la fiche
du client ou du participant avant de rouvrir la pièce.

L’envoi est réservé au propriétaire et aux administrateurs du projet actif.
Le courriel reprend la version enregistrée et inclut un PDF. Si les caractères
utilisés ne sont pas représentables par les polices du PDF, la fenêtre le
signale et le courriel contient la pièce complète en texte UTF-8. Les notes
internes et justificatifs privés restent dans GSA. Une modification de la pièce
ou du destinataire nécessite une nouvelle confirmation. La confirmation de
transmission au serveur de courrier ne garantit pas la réception.
En développement, les courriels de documents restent dans `storage/mail-test/`
au format `.eml`, y compris lorsque la machine dispose d’un service de messagerie.

Les devis et factures reçus acceptent un justificatif, y compris lors de
la création du prestataire avec sa première facture. Choisir une photo ou
un PDF de 25 Mo maximum. GSA réduit localement les fichiers de plus de
500 Ko avant l’enregistrement. Seul le fichier final, de 500 000 octets au
maximum, est conservé dans la base privée. Sur la fiche, le fichier peut être
téléchargé, remplacé ou retiré. Cocher **Retirer le justificatif** puis enregistrer
la pièce pour confirmer le retrait. Avant l’enregistrement, décocher la case
pour conserver le fichier ou choisir un nouveau fichier pour le remplacer.
Conserver l’original séparément si nécessaire.
Si le PDF est verrouillé, signé et trop volumineux, ou impossible à réduire,
utiliser une version plus légère. Un échec conserve le justificatif précédent.

Depuis l’aperçu, choisir **Encaisser** ou **Dépense** pour accéder aux factures
ouvertes de tous les tiers. À côté de **Facture émise** ou **Facture reçue**,
ouvrir **Rechercher et trier**. Toucher **Nom**, **Numéro** ou **Montant** pour
trier, puis de nouveau pour inverser l’ordre.

| Recherche | Factures affichées |
| --- | --- |
| `ste` | Tiers dont le nom commence par « ste », sans distinction de casse ni d’accent |
| `"100"` | Numéro ou montant facturé égal à 100 |
| `100` | Numéro ou montant facturé commençant par 100 |
| `100-120` | Numéro ou montant facturé compris entre 100 et 120, bornes incluses |

Sélectionner une facture préremplit le tiers et le solde restant. À l’enregistrement,
GSA compare le paiement à ce solde après conversion dans la devise de base.
Si le paiement est inférieur, choisir **Oui, garder le solde** pour un paiement
partiel, ou **Non, solder la facture** pour un règlement définitif.
Un excédent doit être confirmé avant de solder la pièce.

Pour un règlement définitif avec écart, préciser si une réduction a été
accordée au client ou obtenue du fournisseur. Le cas échéant, indiquer
son montant dans la devise de base et choisir le compte de réduction.
Le reliquat est imputé au compte **Variation de change**. Le journal
regroupe les lignes sous un seul numéro. Seul le montant réellement payé
affecte les liquidités.

Chaque paiement peut être lié à une seule pièce. Les nouveaux paiements
restent **Non affectés** sans sélection.
Ils comptent dans les montants encaissés ou versés et laissent les pièces ouvertes.
Pour les affecter après coup, ouvrir leur ligne dans **Opérations** et utiliser le
crayon. Les affectations antérieures sont conservées. **Dû** reprend les soldes
ouverts. **Échu** indique la part dont l’échéance est dépassée à Zurich.

Un devis reçu accepté réserve le montant restant après les versements au même
créancier sur le même poste. Les autres devis restent consultables, sans réserver
de budget. Un versement est une dépense unique, visible dans les deux tableaux.

## Partage des frais

Dans **Partage → Personnes**, l’administration peut ajouter une personne par nom
ou l’inviter par courriel. Une personne inscrite par nom peut recevoir une part
ou être désignée comme payeur, sans créer de compte. Une invitation par courriel
donne accès au partage uniquement.
Les fiches de débiteurs et de créanciers ne sont jamais ajoutées automatiquement.
Pour un compte limité au partage, le projet s’ouvre directement sur cet écran
sans volet ni bandeau de navigation.

Chaque superadmin ayant accès au partage peut désactiver **Me compter dans les
nouvelles dépenses** pour ce projet. Il conserve ses droits et, s’il gère le
projet, peut saisir des dépenses pour les autres. Son nom disparaît des choix
de payeur et de répartition des nouvelles dépenses. Les parts déjà attribuées
et les remboursements restent inchangés. Réactiver le bouton pour participer
à nouveau. La mise à jour conserve la participation existante.

1. Ouvrir **Ajouter une dépense**, saisir la description, le montant et la date.
   Si le projet utilise plusieurs devises, choisir celle de la dépense.
2. Cocher les personnes concernées, y compris celle qui a payé si elle participe.
   Chacun saisit ses propres dépenses. Seuls le propriétaire et les administrateurs
   du projet voient **Payé par** et peuvent désigner un autre payeur.
3. Consulter **Répartition** ou ouvrir une dépense pour voir les parts exactes.
   GSA répartit les éventuels centimes restants entre les premières personnes sélectionnées
   dans l’ordre de la liste.
4. Lire ou imprimer le **Décompte final**. Chaque ligne indique qui verse combien
   à qui. Après un versement, l’administration peut noter un remboursement partiel
   ou complet. Les soldes sont recalculés immédiatement.

La liste **Dépenses** affiche le libellé, la date, le payeur et le montant sur
une ligne. Déplier la ligne pour lire le libellé et le nom complets.
Choisir **Modifier** pour corriger le montant, la devise, la date, la description
ou la répartition. Seul l’auteur de la saisie peut la modifier.
L’administration peut aussi corriger ses propres remboursements. Avant la version
0.5.0, GSA ne conservait pas l’auteur. Pour ces anciennes dépenses, le payeur peut
faire la correction. Les anciens remboursements restent consultables.

Pour retirer sa propre saisie, déplier la dépense, choisir **Annuler**
et confirmer. Le total, les parts et les soldes sont recalculés. Les remboursements
restent indépendants. Un remboursement même partiel interdit uniquement
l’annulation des dépenses déjà saisies pour lesquelles le bénéficiaire avait
avancé les frais du payeur. Si le décompte compense des dettes entre plusieurs
personnes sans avance directe entre elles, les avances du bénéficiaire et les
parts dues par le payeur sont protégées. Les nouvelles dépenses restent annulables.
Pour les données antérieures à la version 0.6.0, GSA utilise les dates des
dépenses et des remboursements pour reconstituer cet ordre.

Dans **Personnes**, choisir **Retirer** et confirmer. Les personnes inscrites
par nom et celles qui disposent de droits de gestion peuvent être réintégrées.
Le retrait du partage conserve les droits de gestion. Si le partage constituait
le seul accès, une nouvelle invitation sera nécessaire.

Pour une dépense dans une autre devise du projet, GSA utilise le cours OFDF de
la date de paiement ou, à défaut, le cours antérieur disponible le plus proche.
Déplier la dépense pour consulter le montant d’origine, sa contre-valeur et la
date du cours. Une correction conserve le cours si la date et la devise restent
les mêmes. La répartition, les soldes et les remboursements sont exprimés dans
la devise de base du projet.

Les dépenses et les remboursements du partage restent hors
budget, journal et liquidités. Le retrait d’un accès conserve les parts passées et
retire la personne des prochaines répartitions. Une nouvelle invitation au même
compte dans le même projet retrouve son historique.

Pour une avance à rembourser par le projet, utiliser **Aperçu → Dépense → Payé par**.
**Avances comptables** permet de la rembourser et conserve les anciens partages
déjà comptabilisés avant la version 0.3.0.

## Invitations

Dans **Configuration → Accès au projet**, la liste indique le propriétaire,
les personnes invitées et leur rôle. Toucher **+ Inviter**, saisir l’adresse
courriel et choisir le niveau d’accès. Pour le changer, sélectionner le nouveau
rôle dans la liste puis **Appliquer**. La personne conserve ses dépenses et ses
remboursements.

- **Partage uniquement** permet de saisir ses dépenses communes et de consulter le décompte.
- **Visualisation** ajoute la consultation de la gestion du projet.
- **Saisie** permet aussi de créer des fiches et de saisir des paiements.
- **Administration** donne en plus accès aux corrections, aux justificatifs privés,
  à la configuration et à la gestion des accès.

Les mises à jour sont réservées à l’administration du site. Les projets partagés
apparaissent dans **Mes activités**.

### Utilisateurs et rôles

Les raccourcis **Utilisateurs et rôles** et **Mises à jour** apparaissent uniquement
sur **Mes activités** pour les superadmins, dans l’en-tête sur ordinateur ou dans le
menu sur téléphone. La recherche des utilisateurs accepte un nom, un courriel, un identifiant, un projet
ou un rôle. Sur la fiche d’un autre compte, sélectionner le rôle du projet et
choisir **Appliquer**. Le propriétaire et les rôles des projets archivés sont
affichés en lecture seule.

**Nommer superadmin** et **Retirer le rôle de superadmin** demandent une
confirmation séparée. Un superadmin peut gérer les autres superadmins, changer
les rôles sur tous les projets, créer ou importer des projets et installer les
mises à jour. Consulter les comptes et les justificatifs d’un projet dépend
toujours des droits propres à ce projet. Le changement de rôle du site conserve
les accès aux projets, invalide les codes en cours et impose une reconnexion.
Un superadmin ne peut pas retirer son propre rôle.

## Connexion et profil

Le mot de passe est masqué par défaut. Utiliser l’œil à droite du champ pour
vérifier la saisie, puis l’œil barré pour la masquer.

Sur un appareil personnel, cocher **Rester connecté pendant 7 jours** à la
connexion par mot de passe ou par code. La durée court à partir de la connexion.
Sans cette option, la session expire après 30 minutes d’inactivité.

À la première connexion d’un invité, ouvrir **Code par courriel** ou **Connexion
par code local** et saisir l’adresse invitée et les quatre chiffres reçus.
Pour demander un autre code, renseigner simplement l’adresse ou le pseudonyme
puis toucher le bouton de demande. Le code est à usage unique,
valable cinq minutes, avec cinq essais et quatre envois au plus par période
de quinze minutes. Deux envois sont espacés d’au moins une minute.

Dans **Mon profil**, renseigner le champ **Prénom et nom**
(100 caractères maximum). Ce champ facultatif détermine le nom affiché dans
les partages, y compris pour les dépenses et les remboursements existants.
Les homonymes restent distincts. Les noms ajoutés manuellement au partage
restent indépendants des comptes.

Le **Pseudonyme** et le mode de connexion se règlent séparément.
L’adresse courriel et le pseudonyme
sont interchangeables pour demander un code, le valider ou se connecter avec
son mot de passe. Le code reste envoyé à l’adresse du compte.
Dans **Mon profil**, l’icône de l’activité en haut à droite permet d’y revenir
ou de retrouver directement le partage pour un accès limité aux frais.
Pour quitter la session, choisir **Se déconnecter** dans l’en-tête sur ordinateur
ou dans le menu sur téléphone. Cette commande reste accessible à droite du titre
dans **Mon profil**.

- **Code uniquement** est le choix initial des nouveaux invités.
- **Mot de passe uniquement** désactive les codes de connexion.
- **Mot de passe ou code** permet de choisir à chaque connexion.

Pour établir ou remplacer un mot de passe, saisir et confirmer le nouveau
mot de passe dans le profil. Pour tous les comptes, il doit contenir au moins
huit caractères, dont une majuscule et un caractère spécial.
Enregistrer le profil invalide les autres sessions et les codes en cours.
Après activation du site, l’administrateur peut utiliser les deux méthodes par
défaut sur le serveur de test avec boîte locale. Sur le site déployé, il utilise
son mot de passe tant qu’il n’a pas explicitement activé les codes.

Le courrier utilise PHP `mail()`. Pour le site, configurer le transport du serveur,
`MSA_MAIL_FROM` et l’URL HTTPS de l’application dans `MSA_PUBLIC_URL`. En mode
de développement sans transport local, ou avec `MSA_MAIL_TEST=1`, les messages
restent dans le répertoire privé `storage/mail-test/`. Chaque compte a son
fichier texte. Le plus récent contient le dernier message déposé. Cette boîte
contient des codes temporaires. Ne jamais la publier.

## Export et import de projets

Dans **Mes activités → Exporter un projet**, le propriétaire peut télécharger
un projet actif ou archivé. Le bouton **Exporter le projet** est également
disponible dans la configuration d’un projet actif.

Le fichier `.msa` contient les fiches et leurs notes, le plan comptable,
les budgets et leurs périodes, les écritures et leurs numéros de pièce,
les factures, les devis, les justificatifs, les lettrages et le partage
des frais. **Ce fichier contient des données privées en clair.** Conservez-le
hors du site public et du dépôt Git.

Dans **Mes activités → Importer un projet**, l’administrateur du site choisit
le fichier et peut indiquer un nouveau nom. L’import crée un projet actif
dont cet administrateur devient propriétaire. Si le nom est déjà utilisé,
même dans les archives, il faut en choisir un autre. Les comptes de connexion,
les mots de passe et les autorisations restent sur le site d’origine.
Les fichiers des versions précédentes restent importables. Les anciens invités
restent identifiables dans l’historique des dépenses. Invitez-les à nouveau pour
les prochaines dépenses. L’import ne relie jamais deux comptes sur la seule base
de leur nom.

GSA contrôle le format, les liens internes et la somme de contrôle du fichier
avant de valider l’ensemble de l’import. Une erreur annule la création du
projet. Utilisez uniquement des fichiers de confiance. Pour les projets avec
de nombreux justificatifs, vérifiez les limites de transfert du serveur et
de PHP (`upload_max_filesize` et `post_max_size`).

### Import initial en ligne de commande

L’import local initial utilise `php bin/import-project.php` avec un objet JSON
sur l’entrée standard. Le test `tests/projects.php` fournit un exemple fictif.
Les montants de départ sont dans la devise de base, exprimés en nombres entiers
ou chaînes décimales. Les clés facultatives `base_currency` et `currencies`
indiquent la base et les codes de saisie autorisés. Les mouvements importés
restent sans date. L’import est transactionnel.
Il réserve l’administrateur initial et ne transmet aucune invitation.

## Devises du projet

La **Configuration du projet** permet de choisir CHF, EUR ou USD. La base se verrouille
au premier mouvement et reste toujours acceptée. On peut ensuite modifier
les autres devises de saisie. Désactiver une devise conserve les écritures.

Pour une opération en devise étrangère, GSA utilise le cours du jour du
mouvement, de la réception du devis ou de la facture, ou de la création du devis émis.
Si le cours manque, GSA demande à l’OFDF la journée concernée et conserve les
cours pour toutes les dates explicitement couvertes par la publication.
Si la conversion est indisponible, **Combien** affiche « — ». La fiche
conserve la devise et le montant saisis. Un devis reçu peut rester en attente
jusqu’à la disponibilité du cours. Modifier la date de réception d’un devis
accepté recalcule sa contre-valeur au cours de la nouvelle date.
Changer la devise de base recalcule les contre-valeurs des devis reçus acceptés
et des factures reçues avec une devise enregistrée.
En cas d’indisponibilité, **Mettre à jour le cours OFDF** relance la recherche
immédiatement. Si le cours du jour manque, GSA utilise le cours officiel OFDF
antérieur le plus proche disponible. La recherche en ligne remonte jusqu’à sept
jours en quatre secondes maximum. Si le service est en panne, GSA peut utiliser
un cours antérieur déjà enregistré, même plus ancien. La confirmation indique
alors la date du cours retenu. La date de la pièce reste inchangée. Le cours
n’est jamais recopié à une date pour laquelle il ne figurait pas dans le bulletin.

L’installation intègre au cache le cours du 13 décembre 2026 sauvegardé par GSA
à partir du bulletin OFDF publié le 11 décembre. Elle préserve les cours déjà
présents. Pour le 15 décembre, le cours du 14 reste prioritaire sur celui du 13
si celui du 15 manque.

En cas d’échec, GSA affiche la cause et attend une action de l’utilisateur.
Le navigateur ne relance plus la recherche automatiquement. Le bouton ne transmet
pas le justificatif. Vérifier le taux puis confirmer l’enregistrement du devis ou
du mouvement. Après un premier échec de l’enregistrement, joindre à nouveau
tout fichier signalé comme manquant. Les recherches déclenchées par l’enregistrement
restent espacées de 15 minutes par date.

Pour EUR et USD, GSA utilise les deux cours en CHF de la
même publication et arrondit une seule fois au centime. Les montants d’origine,
le taux appliqué et la contre-valeur sont figés à l’enregistrement.

Les liquidités disponibles reprennent les entrées et les sorties de fonds
du projet dans la devise de base, y compris les remboursements qui le concernent.
La consultation et `php bin/rates.php` lisent uniquement
les données locales. Aucune tâche quotidienne de téléchargement n’est nécessaire.

## Vérifications avant publication

GSA affiche l’année, le trimestre et le numéro de publication sur au moins deux
chiffres, par exemple **2026Q4.07**. Pour que les installations antérieures
reconnaissent la mise à jour, saisir `2026.4.07` dans `app/VERSION`.
Le manifeste utilise cette valeur pour la comparaison et indique le libellé
dans `display_version`. Puis lancer

```bash
php bin/manifest.php
php tests/projects.php
php tests/budget.php
php tests/journal.php
php tests/invitations.php
php tests/attachments.php
php tests/transfer.php
php tests/updates.php
```

La première commande recalcule les empreintes des fichiers de `app/` dans
`RELEASE.json`. Les tests vérifient le suivi des projets, les conversions,
l’installation simulée et le retour arrière sur des bases temporaires.
Ces commandes ne publient rien.

Le test facultatif du site demande Node, Playwright, Chromium, `pdftotext` et les outils
de traitement des justificatifs. Il utilise des bases temporaires et les ports
18091, 18093, 18095, 18097, 18098, 18099, 18100, 18101, 18104 et 18105. Il contrôle le démarrage, l’activation, les
accès, la connexion sur mobile et ordinateur et les parcours de saisie.

```bash
npx playwright test tests/site.spec.cjs --workers=1
```

Définir `MSA_TEST_OFFLINE=0` pour inclure la consultation de GitHub. Les captures sont dans `test-results/playwright/`.

La publication est une étape manuelle distincte. Une fois les changements
approuvés, inclure le code testé et son manifeste dans le même commit sur
[main](https://github.com/antoinemelo/webeLi-gsa). Toute personne autorisée
à modifier cette branche peut livrer du code au site.

## Installation sur un site

Pour passer de MSA à GSA 0.4.0, sauvegarder le stockage privé puis déployer aussi
le nouveau lanceur `public/index.php` et les outils. L’ancien gestionnaire de mises
à jour ne reconnaît pas les nouvelles icônes et le manifeste web. Si une version
est déjà active dans `storage/releases/`, vérifier que le site sert la nouvelle
version de `app/`. Conserver `msa.sqlite`, les archives `.msa` et les variables
`MSA_*` existantes. Les sessions utilisent le sous-dossier privé `sessions/`.
Une reconnexion est nécessaire à la transition.

Les icônes d’installation sont fournies en 180, 192 et 512 pixels. Si un ancien
raccourci conserve son icône, le retirer puis ajouter à nouveau GSA à l’écran
d’accueil.

Pour la première mise en ligne, copier `bootstrap.php`, `public/`, `app/`
et `bin/` dans un répertoire dédié. Configurer la racine web sur `public/`
avec HTTPS. Utiliser un stockage privé propre au site, hors de cette racine,
accessible en écriture par PHP. Ne pas transférer les données de test.

Le traitement des justificatifs utilise PHP Fileinfo et proc_open, ImageMagick
(`magick` ou `convert`), Ghostscript (`gs`), Poppler (`pdfinfo`), `timeout`
et le gestionnaire de limites du système (`prlimit` sous Linux, `limits` sous
FreeBSD). GSA cherche ces exécutables dans `/usr/bin`, `/usr/local/bin` et
`/bin`. Le test `php tests/attachments.php` vérifie le traitement avec des
fichiers fictifs. Les photos HEIC et AVIF dépendent des formats disponibles
dans ImageMagick. Autoriser les requêtes PUT jusqu’à 25 Mo vers le point d’entrée
PHP pour la réduction avant envoi du formulaire. Le répertoire temporaire
de PHP doit rester privé et accessible en écriture.

Exécuter `php bin/activation.php` avec le même accès au stockage que le site,
puis créer le compte administrateur depuis la page de connexion.
Laisser `MSA_DEV` désactivé sur cette installation.

Sous **Mes activités → Mises à jour**, vérifier la version puis
confirmer l’installation. Un indicateur affiche la version en cours
d’installation et le temps écoulé. Garder la page ouverte jusqu’à la
confirmation ou au message d’erreur. GSA relit le manifeste sur le dépôt public, vérifie
le commit et les empreintes SHA-256 des fichiers, sauvegarde SQLite et active
la nouvelle version. Les anciennes versions restent disponibles. Seul le
contenu de `app/` est mis à jour. Les modifications du lanceur et des outils
demandent une intervention distincte. Les tables du projet sont mises à jour à son ouverture.

Pour revenir au code précédent, utiliser le nom du dossier correspondant
dans `storage/backups/` avec `php bin/rollback.php NOM_DU_DOSSIER`.
Cette commande conserve la base en cours. La copie SQLite de sauvegarde
reste disponible séparément.
