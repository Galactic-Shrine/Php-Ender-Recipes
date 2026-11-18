# Ender Recipes

Moteur de recettes déclaratives. Prévisualisation, contraintes Composer, application idempotente, registre dans le stockage choisi, refus des conflits et retrait des éléments non modifiés.

Le moteur ne lance aucun script ou commande fourni par une recette. Les catalogues officiels et communautaires restent dans leurs projets séparés ; les catalogues locaux sont sélectionnés explicitement.

[Commandes et format](../Php-Ender-Documentation/RECIPES.md) · [Schéma JSON](recipe.schema.json)

Tests depuis Php-Ender-QualityAssurance :

    php vendor/bin/phpunit --configuration phpunit.xml --filter RecipeTest
