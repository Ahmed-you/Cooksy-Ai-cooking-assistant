function RecipeGrid({ recipes, onSelectRecipe }) {
  if (!recipes || recipes.length === 0) {
    return null;
  }

  return (
    <div className="recipeGridView-container">
      {recipes.map((recipe) => (
        <div
          className="recipe-item-container"
          key={recipe.id}
          onClick={() => onSelectRecipe(recipe)}
        >
          <img
            src={recipe.image || "/imgs/noImageFound.png"}
            alt={recipe.title}
            className="recipe-thumbnail"
          />

          <div className="recipe-title">{recipe.title}</div>
        </div>
      ))}
    </div>
  );
}

export default RecipeGrid;