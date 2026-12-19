# MSA — Suivi des fonctionnalités

## Tricount — Dépenses partagées

- [x] Choisir les personnes autorisées à participer au partage des dépenses du projet.
- [x] Indiquer qui a payé et distinguer une avance personnelle d’un paiement effectué avec les fonds du projet.
- [x] Sélectionner les bénéficiaires de chaque dépense et répartir le montant entre eux à parts égales.
- [x] Rattacher chaque dépense partagée à son poste budgétaire et la compter une seule fois.
- [x] Afficher pour chacun le montant avancé, sa part et le solde à recevoir ou à verser.
- [x] Calculer qui doit rembourser qui et combien.
- [x] Enregistrer les remboursements partiels ou complets et actualiser les soldes sans créer une deuxième dépense.

## Administration

- [x] Créer un projet depuis l’interface et choisir les libellés adaptés aux entreprises ou associations.
- [x] Accéder à « Mes projets » par le logo, rechercher, archiver et réactiver un projet.
- [x] Modifier le nom, les libellés et les devises dans la configuration de chaque projet.
- [x] Exporter un projet et l’importer sous un autre nom ou sur une autre installation, sans les accès.
- [x] Inviter des utilisateurs dans une ou plusieurs entreprises, associations ou projets.
- [x] Afficher le propriétaire et les invités dans la configuration et inviter depuis une fenêtre modale.
- [x] Attribuer et retirer les droits par projet, avec un rôle d’administration et un rôle de saisie des revenus et dépenses.
- [ ] Permettre aux utilisateurs autorisés d’ajouter des débiteurs et des créanciers lors de la saisie.
- [x] Afficher pour chaque utilisateur les projets qu’il possède et ceux auxquels il a été invité.
- [x] Permettre aux invités de se connecter par mot de passe ou code à quatre chiffres envoyé par courriel.
- [x] Choisir son mode de connexion et définir son mot de passe dans Mon profil.
- [x] Utiliser le nom d’utilisateur ou l’adresse courriel pour les deux modes de connexion.
- [x] Vérifier la réception d’un courriel de test du serveur de destination.

## Comptabilité

- [x] Numéroter le plan comptable par projet, avec ou sans montant budgété.
- [x] Configurer les numéros et le fonctionnement des neuf types dans un formulaire ou en texte.
- [x] Composer le budget, la balance, le bilan et le résultat avec des listes ou des intervalles.
- [x] Choisir une icône de projet et ouvrir son aperçu depuis cette icône.
- [ ] Appliquer le sens débit et crédit du type de compte lors de l’enregistrement des écritures.
- [ ] Gérer plusieurs comptes bancaires et caisses.
- [x] Rechercher un mouvement et corriger le montant ou le libellé d’un paiement depuis la fiche concernée.
- [x] Corriger les factures et encaissements des débiteurs en fenêtre modale en conservant le tableau filtré et sa position.
- [x] Revenir à la liste de départ après une saisie et trier chaque colonne des débiteurs et des créanciers.
- [x] Numéroter les écritures sur six chiffres par projet, dès 100000, hors devis.
- [x] Filtrer les opérations par type, personne ou entreprise, poste et texte.
- [x] Corriger les paiements dans Opérations, y compris la date et les dépenses sans prestataire.
- [x] Saisir une extourne manuelle indépendante en conservant l’écriture originale.
- [x] Corriger la date, le libellé et le montant depuis le journal en conservant les comptes.
- [ ] Conserver un historique des modifications.
- [x] Joindre une photo ou un PDF de 500 Ko maximum aux factures et devis reçus avec réduction automatique.
- [ ] Étendre les justificatifs aux autres écritures.

| Type de compte | Débit | Crédit | Code |
|---|:---:|:---:|:---:|
| Actif | + | − | pm |
| Actif négatif | − | + | mp |
| Passif | − | + | mp |
| Passif négatif | + | − | pm |
| Revenu | − | + | mp |
| Revenu négatif | + | − | pm |
| Charge | + | − | pm |
| Charge négative | − | + | mp |

## Budget

- [x] Créer des postes de dépenses et y affecter les dépenses réelles.
- [x] Réserver le solde des devis acceptés en déduisant les versements déjà effectués au même prestataire sur le même poste.
- [x] Modifier le nom et le montant des postes budgétaires.
- [ ] Supprimer les postes inutilisés.
- [x] Gérer et imprimer le budget depuis Documents.
- [x] Créer, copier, sélectionner, modifier et supprimer des versions datées du budget sans supprimer les écritures.
- [x] Afficher le dernier budget consulté par utilisateur et par projet, et isoler les écritures sans date.
- [x] Configurer les neuf types de postes par projet, les signes autorisés et les noms.
- [x] Séparer les postes hors comptabilité et calculer les totaux nets par type.
- [x] Afficher et imprimer les balances de vérifications avec soldes initial et final, débit et crédit de la période.
- [x] Suivre les liquidités, les créances et les dettes au budget à partir des soldes existants.
- [x] Créer des postes de revenus et y fixer des objectifs.
- [x] Saisir des revenus hors participations et les rattacher à un poste.
- [x] Affecter les participations, cotisations et règlements de clients aux postes de revenus.
- [ ] Comparer les revenus et les dépenses prévus et réalisés pour chaque activité.

## Débiteurs et créanciers

- [x] Séparer les informations à imprimer des notes internes sur les fiches de tiers.
- [x] Saisir un versement depuis le montant dû ou échu.
- [x] Rechercher les fiches, les ajouter ou les corriger avec le crayon et bloquer le retrait dès le premier paiement.
- [x] Suivre les participations individuelles et les encaissements partiels.
- [x] Distinguer devis et factures avec leurs libellés et conserver les devis refusés dans l’historique.
- [x] Suivre plusieurs factures par créancier, les soldes ouverts ou échus et lettrer les versements sur la facture choisie.
- [x] Conserver les paiements non affectés jusqu’au choix d’une pièce.
- [x] Émettre et imprimer les factures pour les clients, les cotisations et les participations.
- [x] Accéder aux devis depuis les deux listes de tiers et imprimer les devis et les factures.
- [ ] Gérer les cotisations récurrentes.
- [x] Suivre plusieurs montants dus par débiteur et affecter les encaissements aux factures correspondantes.
- [x] Suivre les échéances et les retards de paiement des débiteurs.
- [ ] Générer des rappels de paiement.
- [ ] Envoyer les factures et les rappels par courriel.

## Devises et liquidités

- [x] Choisir la devise de base et les devises de saisie parmi CHF, EUR et USD. Verrouiller la base au premier mouvement.
- [x] Afficher les opérations dans la devise de base et utiliser la date de réception pour convertir les devis reçus.
- [x] Afficher les liquidités disponibles dans la devise de base.
- [x] Saisir et imprimer les devis émis et reçus en devises étrangères.
- [ ] Saisir des factures en devises étrangères.

## Reporting

- [x] Proposer un catalogue de rapports imprimables dans Documents.
- [x] Consulter et imprimer le journal des écritures.
- [x] Produire un bilan à une date donnée et un compte de résultat pour une période.
- [x] Générer des extraits de compte pour les liquidités et les tiers.
- [x] Produire les états des créances et des dettes.
- [x] Produire un rapport comparant le budget, les engagements et les montants réalisés.
- [x] Définir les dates de l’exercice et choisir la période du bilan, du résultat, de la balance et du journal.
- [x] Consulter et modifier les factures, encaissements et versements depuis un extrait de compte.
- [ ] Exporter les rapports aux formats PDF, Excel et CSV.
- [ ] Planifier la génération et l’envoi automatique des rapports.
