export function hasSearchIntent(extraction) {
  if (!extraction?.ready) return false;

  if (extraction.search_mode === "recipe_name") {
    return typeof extraction.recipe_name === "string" && extraction.recipe_name.trim().length > 0;
  }

  if (extraction.search_mode === "ingredients") {
    return (
      Array.isArray(extraction.ingredients) &&
      extraction.ingredients.some(
        (ingredient) => typeof ingredient === "string" && ingredient.trim().length > 0,
      )
    );
  }

  return false;
}
