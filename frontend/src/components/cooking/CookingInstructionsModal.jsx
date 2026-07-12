import { useRef, useState } from "react";

function CookingInstructionsModal({ recipe, onClose }) {
  const stepsContainerRef = useRef(null);
  const [scrollPercent, setScrollPercent] = useState(0);

  if (!recipe) return null;

  const steps = recipe.analyzedInstructions?.[0]?.steps || [];

  function handleScroll() {
    const container = stepsContainerRef.current;

    if (!container) return;

    const scrollTop = container.scrollTop;
    const scrollHeight = container.scrollHeight - container.clientHeight;

    if (scrollHeight <= 0) {
      setScrollPercent(100);
      return;
    }

    setScrollPercent((scrollTop / scrollHeight) * 100);
  }

  return (
    <div className="modal instructionPage">
      <div className="modal-content">
        <div className="cooking-header">
          <button
            className="return-icon instructionPage-returnBTN"
            onClick={onClose}
            aria-label="Back to recipe details"
          >
            <svg
              width="37"
              height="37"
              viewBox="0 0 37 37"
              fill="none"
              xmlns="http://www.w3.org/2000/svg"
            >
              <circle className="icon-bg" cx="18.5" cy="18.5" r="18.5" fill="#fff8f0" />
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

          <div className="module-title">Cooking</div>

          <div className="scrollIndicator-container">
            <div
              className="scrollIndicator"
              style={{ width: `${scrollPercent}%` }}
            ></div>
          </div>
        </div>

        <div
          className="steps-container"
          ref={stepsContainerRef}
          onScroll={handleScroll}
        >
          {steps.length === 0 ? (
            <div className="step">
              <div className="step-number">No steps found</div>
              <div className="step-instruction-text">
                This recipe does not have cooking instructions yet.
              </div>
            </div>
          ) : (
            steps.map((step) => (
              <div className="step" key={step.number}>
                <div className="step-number">Step {step.number}</div>

                <div className="step-instruction-text">{step.step}</div>

                {step.ingredients && step.ingredients.length > 0 && (
                  <div className="ingredients-container step-ingredients-container-adjusted">
                    <div className="ingredients-title step-ingredients-title-adjusted">
                      Ingredients
                    </div>

                    <div className="ingredients-imgs-container step-ingredients-imgs-container-adjusted">
                      {step.ingredients.map((ingredient) => (
                        <div
                          className="ingredient"
                          key={ingredient.id || ingredient.name}
                        >
                          <div className="ingredient-img step-ingredient-img-adjusted">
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
                  </div>
                )}
              </div>
            ))
          )}
        </div>
      </div>
    </div>
  );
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

export default CookingInstructionsModal;