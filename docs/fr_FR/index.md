# Plugin Natural Light

Plugin permettant de gérer la notion de naturalLight pour **Jeedom**.

# Introduction 

La luminosité naturelle évolue en fonction de l'heure de la journée.
Elle est de couleur chaude au matin (jaune), puis devient de plus en plus froide (blanche) vers le milieu de la journée, puis décline en fin de journée pour redevenir une couleur chaude.
Pour respecter le cycle circadien et favoriser le sommeil, il est intéressant de moduler aussi l'éclairage de nos maisons pour coller au plus prêt à ce changement.
A noter : la lumière froide de nos lampes LED peut perturber le sommeil.


# Configuration du plugin

La configuration est simple.

Dans **Plugins → Gestion des plugins → Natural Light**, la section **Configuration** affiche le numéro de version du plugin, suivi de **(beta)** si Jeedom identifie l'installation comme bêta.

## Emplacement

Le plugin s'adapte à l'emplacement de Jeedom.
Il faut donc vérifier que cela est correctement renseigné
Dans le menu Réglages/Système/Configuration, puis dans l'onglet Général, voir la section Coordonnées
La latitude et la longitude doivent être des valeurs numériques valides. L'altitude est facultative (0 m par défaut). Si les coordonnées sont absentes ou invalides, la gestion par position du soleil est ignorée ; la gestion de luminosité par horaires reste disponible.

![Configuration Plugin](../images/Param_Coordonnées.png)

## Onglet Equipement

Lors de la création de l'équipement, l'onglet Equipement est standard.
Renseigner le nom, l'objet parent et les options souhaités.
cocher "Activer".
Il n'est pas nécessaire de cocher "Visible", les informations affichées seront plus utiliser pour du debug (Sun Elevation, Temperature Color - voir la section Commandes)

![Configuration Plugin](../images/Equipement_Equipement.png)

## Onglet Lumières

Cet onglet permet de sélectionner la lampe qu'on souhaite gérer.

Le paramétrage s'effectue sur 3 zones :
- Lampe état : Renseigner la commande qui permet de connaitre l'état de la lampe
    La commande doit avoir le type générique "Lumière état" (LIGHT_STATE) 

- Température lampe :
Cette partie permet de gérer la modification de la température couleur de la lampe.
- Activer : Permet d'activer cette partie
- Désactivation automatique : met en pause la gestion après une modification manuelle (un écart d'une unité est toléré pour les retours arrondis). La pause persiste jusqu'à l'extinction de la lampe ; la commande « Reprendre l'automatisation » permet aussi de la lever manuellement.
- Température couleur : la commande de la lampe permettant de modifier la température couleur.
    La commande doit avoir le type générique "Lumière luminosité" (LIGHT_SET_COLOR_TEMP)
Note : Le choix de la commande de la lampe permet de récupérer les valeurs min et max par défaut de la commande lors de l'enregistrement
- Le retour d'état de la commande doit être associé pour utiliser la désactivation automatique. Sans retour d'état, le réglage automatique continue de fonctionner, mais une valeur manuelle ne peut pas être détectée.
- Valeur min et max : valeur minimum et maximum, dans l'unité de la commande (mired, kelvin, pourcentage, etc.).
La valeur Température couleur sera alors modifiée automatiquement selon l'élévation du soleil, tout en respectant ces bornes.
- Condition de lancement : Condition pour que la gestion soit activée.
    Si non renseignée, alors la température est modifiée comme souhaitée. Une condition invalide bloque le réglage et est signalée dans les logs.

- Luminosité lampe :
Cette partie permet de gérer la modification de la luminosité de la lampe.
- Activer : Permet d'activer cette partie
- Désactivation automatique : met en pause la gestion après une modification manuelle (un écart d'une unité est toléré pour les retours arrondis). La pause persiste jusqu'à l'extinction de la lampe ; la commande « Reprendre l'automatisation » permet aussi de la lever manuellement.
- Luminosité : Pla commande de la lampe permettant de modifier la luminosité.
    La commande doit avoir le type générique "Lumière slider" (LIGHT_SLIDER)
 Note : Le choix de la commande de la lampe permet de récupérer les valeurs min et max par défaut de la commande lors de l'enregistrement
- Le retour d'état de la commande doit être associé pour utiliser la désactivation automatique. Sans retour d'état, le réglage automatique continue de fonctionner, mais une valeur manuelle ne peut pas être détectée.
- Valeur min et max : valeur minimum et maximum, dans l'unité configurée sur la commande (souvent entre 0 et 254).
La valeur Luminosité sera alors modifiée automatiquement selon les horaires, tout en respectant ces bornes.
- Heure matin : Heure à partir de laquelle la luminosité va passer du minimum au maximum.
- Durée : durée entière en minutes (de 0 à 1440). Une durée de 0 applique immédiatement la valeur cible.
- Heure soir : Heure à partir de laquelle la luminosité va passer du maximum au minimum.
- Durée : durée entière en minutes (de 0 à 1440). La transition du soir peut se poursuivre après minuit.
Les heures sont au format HH:MM ; une commande peut aussi fournir une heure au format HMM/HHMM (par exemple 600 pour 06:00). L'heure du matin doit précéder celle du soir et les transitions ne doivent pas se chevaucher.
- Condition de lancement : Condition pour que la gestion soit activée.
    Si non renseignée, alors la luminosité est modifiée comme souhaitée.


![Configuration Plugin](../images/Equipement_Lumi%C3%A8res.png)

## Onglet Commandes

L'onglet Commandes permet de voir les commandes créées :
- Rafraichir : permet de forcer le calcul de la couleur à appliquer.
- Reprendre l'automatisation : réactive et applique les réglages automatiques, même après une modification manuelle.
- Luminosité : Indique la luminosité qui sera à appliquer.
- Sun Elevation : Indique l'élévation du soleil.
- Temperature color : Température couleur qui sera à appliquer.

![Configuration Plugin](../images/Equipement_Commandes.png)

## Journal des versions

[Consulter le journal des versions](changelog.md). Ce journal est commun aux installations stables et bêta.
