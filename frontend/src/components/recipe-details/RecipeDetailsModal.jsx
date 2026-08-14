import { useEffect, useState } from "react";
import { cooksyApi } from "../../api/cooksyApi";
import { Link, useRouter } from "../../router";
import { useCooksy } from "../../state";
import { Alert, AppShell, FavoriteButton, Icon, PageLoading } from "../ui";

function Fact({ icon, label, value }) {
  return <div className="recipe-fact"><span><Icon name={icon}/></span><div><small>{label}</small><strong>{value}</strong></div></div>;
}

function nutrientLabel(name) {
  return name.charAt(0).toUpperCase() + name.slice(1).replaceAll("_", " ");
}

export function RecipePage({ recipeId }) {
  const [recipe, setRecipe] = useState(null);
  const [servings, setServings] = useState(1);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [checkedIngredients, setCheckedIngredients] = useState(() => new Set());
  const { user } = useCooksy();
  const { pathname, navigate } = useRouter();

  useEffect(() => {
    let active = true;
    cooksyApi
      .recipe(recipeId)
      .then((data) => {
        if (active) {
          setRecipe(data.recipe);
          setServings(data.recipe.servings || 1);
          setError("");
        }
      })
      .catch((requestError) => {
        if (active) setError(requestError.message);
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
  }, [recipeId]);

  if (loading) return <AppShell><PageLoading label="Plating your recipe..."/></AppShell>;
  if (error || !recipe) return <AppShell><main className="content-page"><Alert>{error || "Recipe not found."}</Alert><button className="secondary-button" onClick={() => navigate("/search")}>Back to recipes</button></main></AppShell>;
  if (Number(recipe.id) !== Number(recipeId)) return <AppShell><main className="content-page"><Alert>Recipe not found.</Alert><button className="secondary-button" onClick={() => navigate("/search")}>Back to recipes</button></main></AppShell>;

  const nutrition = Object.entries(recipe.nutrition || {});
  const baseServings = recipe.servings || 1;
  const startCooking = () => navigate(`/recipes/${recipe.id}/cook`);
  const saveAction = () => {
    if (!user) navigate(`/login?returnTo=${encodeURIComponent(pathname)}`);
  };
  const toggleIngredient = (key) => {
    setCheckedIngredients((current) => {
      const next = new Set(current);
      if (next.has(key)) next.delete(key);
      else next.add(key);
      return next;
    });
  };

  return (
    <AppShell>
      <main className="recipe-page">
        <Link className="back-link" to="/search"><Icon name="arrowLeft" size={17}/>Back to recipe results</Link>
        <section className="recipe-hero">
          <div className="recipe-hero__image"><img src={recipe.image || "/imgs/noImageFound.png"} alt={recipe.title}/></div>
          <div className="recipe-hero__info">
            <div className="tag-row">
              {recipe.vegetarian && <span><Icon name="leaf" size={15}/>Vegetarian</span>}
              {recipe.gluten_free && <span>Gluten free</span>}
              {(recipe.cuisines || []).slice(0, 2).map((cuisine) => <span key={cuisine}>{cuisine}</span>)}
              {!recipe.vegetarian && !recipe.gluten_free && !(recipe.cuisines || []).length && <span>Cooksy pick</span>}
            </div>
            <h1>{recipe.title}</h1>
            <p>{recipe.summary || "A flavorful recipe selected to match your cooking request."}</p>
            <div className="recipe-facts">
              <Fact icon="clock" label="Prep & cook" value={recipe.ready_in_minutes ? `${recipe.ready_in_minutes} min` : "Flexible"}/>
              <Fact icon="servings" label="Serves" value={recipe.servings || "Varies"}/>
              <Fact icon="calories" label="Calories" value={recipe.calories ? `${Math.round(recipe.calories)} kcal` : "See nutrition"}/>
            </div>
            <div className="recipe-actions">
              <button className="primary-button" onClick={startCooking}><span>Start cooking</span><Icon name="arrowRight"/></button>
              <span onClick={saveAction} role="presentation"><FavoriteButton recipe={recipe} className="favorite-button--labeled"/></span>
            </div>
          </div>
        </section>

        <section className="recipe-body">
          <div className="recipe-body__main">
            <section className="recipe-section">
              <div className="recipe-section__heading">
                <div><h2>Ingredients</h2><p className="ingredient-helper">Check off ingredients as you gather them.</p></div>
                <div className="serving-control" aria-label="Recipe servings">
                  <button type="button" aria-label="Decrease servings" onClick={() => setServings((current) => Math.max(1, current - 1))}>−</button>
                  <span>{servings}</span>
                  <button type="button" aria-label="Increase servings" onClick={() => setServings((current) => Math.min(20, current + 1))}>+</button>
                </div>
              </div>
              <div className="ingredient-list">
                {(recipe.ingredients || []).map((ingredient, index) => {
                  const key = `${ingredient.id}-${index}`;
                  return (
                  <label className={`ingredient-row ${checkedIngredients.has(key) ? "is-checked" : ""}`} key={key}>
                    <input type="checkbox" checked={checkedIngredients.has(key)} onChange={() => toggleIngredient(key)}/>
                    <span>{ingredient.amount != null
                      ? `${Math.round((ingredient.amount * servings / baseServings) * 100) / 100}${ingredient.unit ? ` ${ingredient.unit}` : ""} ${ingredient.name}`
                      : ingredient.original || ingredient.name}</span>
                  </label>
                )})}
              </div>
            </section>
            <section className="recipe-section instructions-preview">
              <h2>Instructions</h2>
              {(recipe.instructions || []).length ? recipe.instructions.map((step) => (
                <div className="instruction-row" key={step.number}><strong>{step.number}</strong><div><h3>{step.step.split(/[.!?]/)[0] || `Step ${step.number}`}</h3><p>{step.step}</p></div></div>
              )) : <p className="muted-copy">Step-by-step instructions are not available for this recipe.</p>}
            </section>
          </div>
          <aside className="recipe-sidebar">
            <section className="nutrition-card">
              <p className="eyebrow">PER SERVING</p>
              <h2>Nutrition</h2>
              {nutrition.length ? <div className="nutrition-list">{nutrition.filter(([name]) => ["calories", "protein", "carbohydrates", "fat"].includes(name)).map(([name, nutrient]) => <div key={name}><span>{name === "carbohydrates" ? "Carbs" : nutrientLabel(name)}</span><strong>{nutrient.amount ?? "-"} {nutrient.unit}</strong></div>)}</div> : <p className="muted-copy">Nutrition details were not provided for this recipe.</p>}
            </section>
            <section className="source-card"><Icon name="sparkle"/><div><h3>Cook&apos;s Tip</h3><p>For an extra kick, add a pinch of red chili flakes or a little freshly cracked pepper before serving.</p></div></section>
          </aside>
        </section>
      </main>
    </AppShell>
  );
}

export default RecipePage;
