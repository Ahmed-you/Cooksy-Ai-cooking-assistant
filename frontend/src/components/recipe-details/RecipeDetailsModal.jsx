function RecipeDetailsModal({ recipe, onClose, onStartCooking }) {
  if (!recipe) return null;

  const ingredients = collectIngredients(recipe);
  const aboutRecipe = generateAboutRecipe(recipe);

  return (
    <div className="modal recipeDetails">
      <div className="modal-content">
        <div
          className="panner-container"
          style={{
            backgroundImage: `url(${getHighResImage(recipe.image)})`,
          }}
        >
          <button
            className="return-icon recipeDetails-returnBTN"
            onClick={onClose}
            aria-label="Close recipe details"
          >
            <svg
              width="37"
              height="37"
              viewBox="0 0 37 37"
              fill="none"
              xmlns="http://www.w3.org/2000/svg"
            >
              <circle
                className="icon-bg"
                cx="18.5"
                cy="18.5"
                r="18.5"
                fill="#ffefdc"
              />
              <path
                d="M20.4324 10.4929L12.8597 18.1658"
                stroke="currentColor"
                strokeWidth="1.7"
                strokeLinecap="round"
              />
              <path
                d="M20.5914 25.5713L12.8598 18.1657"
                stroke="currentColor"
                strokeWidth="1.7"
                strokeLinecap="round"
              />
            </svg>
          </button>
        </div>

        <div className="about-recipe-container">
          <div className="floating-island">
            <h1 className="title">{recipe.title}</h1>

            <div className="line"></div>

            <div className="recipe-info-icons-container">
              <div className="vegetarian-container">
                <img src="/imgs/vegetarianIcon.svg" alt="Vegetarian" />
                <div>{recipe.vegetarian ? "Vegetarian" : "Not Vegetarian"}</div>
              </div>

              <div className="servings-container">
                <img width="40" src="/imgs/serving.png" alt="Servings" />
                <div>{recipe.servings || "?"} Servings</div>
              </div>

              <div className="likes-container">
                <img src="/imgs/like.svg" alt="Likes" />
                <div>{recipe.aggregateLikes || 0} Likes</div>
              </div>
            </div>
          </div>

          <div className="about-recipe-description-container">
            <div className="about-recipe-title">About Recipe</div>
            <div className="about-recipe-text">{aboutRecipe}</div>
          </div>
        </div>

        {ingredients.length > 0 && (
          <div className="ingredients-container">
            <div className="ingredients-title">Ingredients</div>

            <div className="ingredients-imgs-container">
              {ingredients.map((ingredient) => (
                <div
                  className="ingredient"
                  key={ingredient.id || ingredient.name}
                >
                  <div className="ingredient-img">
                    <img
                      src={getIngredientImage(ingredient)}
                      alt={getIngredientName(ingredient)}
                      onError={(event) => {
                        event.currentTarget.src = "/imgs/noImageFound.png";
                      }}
                    />
                  </div>

                  <div className="ingredient-name">
                    {getIngredientName(ingredient)}
                  </div>
                </div> 
              ))}
            </div>

            <div className="button-container">
              <div
                className="start-cooking-button"
                onClick={() => onStartCooking(recipe)}
              >
                <p>Start Cooking</p>
                <img src="/imgs/send-icon-noBG.svg" alt="" />
              </div>
            </div>
          </div>
        )}
      </div>
    </div>
  );
}

function getHighResImage(image) {
  if (!image) return "/imgs/noImageFound.png";
  return image.replace(/-\d+x\d+\.jpg$/, "-636x393.jpg");
}

function stripHtml(htmlText = "") {
  return htmlText.replace(/<[^>]*>/g, "");
}

function generateAboutRecipe(recipe) {
  const summary = stripHtml(recipe.summary || "");

  const calories = summary.match(/(\d+)\s*calories/i);
  const protein = summary.match(/(\d+)g\s*of\s*protein/i);
  const fat = summary.match(/(\d+)g\s*of\s*fat/i);

  const parts = [];

  if (calories) parts.push(`${calories[1]} calories`);
  if (protein) parts.push(`${protein[1]}g of protein`);
  if (fat) parts.push(`${fat[1]}g of fat`);

  let about = "";

  if (parts.length > 0) {
    about += `Each serving contains ${parts.join(", ")}. `;
  }

  if (recipe.servings) {
    about += `Serves ${recipe.servings} people. `;
  }

  if (recipe.pricePerServing) {
    const dollars = (recipe.pricePerServing / 100).toFixed(2);
    about += `Costs about $${dollars} per serving.`;
  }

  return about || summary || "No recipe description available.";
}

function collectIngredients(recipe) {
  const steps = recipe.analyzedInstructions?.[0]?.steps || [];
  const ingredientsMap = new Map();

  steps.forEach((step) => {
    step.ingredients?.forEach((ingredient) => {
      const key = ingredient.id || ingredient.name || ingredient.localizedName;

      if (!ingredientsMap.has(key)) {
        ingredientsMap.set(key, ingredient);
      }
    });
  });

  return Array.from(ingredientsMap.values());
}

function getIngredientName(ingredient) {
  return ingredient.localizedName || ingredient.name || "Ingredient";
}

function getIngredientImage(ingredient) {
  if (!ingredient.image) return "/imgs/noImageFound.png";

  if (ingredient.image.startsWith("http")) {
    return ingredient.image;
  }

  return `https://spoonacular.com/cdn/ingredients_250x250/${ingredient.image}`;
}

export default RecipeDetailsModal;
