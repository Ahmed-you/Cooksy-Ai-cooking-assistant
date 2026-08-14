import { useEffect, useState } from "react";
import { cooksyApi } from "../../api/cooksyApi";
import { Link } from "../../router";
import { Alert, AppShell, EmptyState, Icon, PageLoading } from "../ui";

export function CookingPage({ recipeId }) {
  const [recipe, setRecipe] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [stepIndex, setStepIndex] = useState(0);

  useEffect(() => {
    let active = true;
    cooksyApi
      .recipe(recipeId)
      .then((data) => {
        if (active) setRecipe(data.recipe);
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

  if (loading) return <AppShell><PageLoading label="Preparing guided cooking..."/></AppShell>;
  if (error) return <AppShell><main className="content-page"><Alert>{error}</Alert></main></AppShell>;

  const steps = recipe?.instructions || [];
  if (!recipe || !steps.length) {
    return <AppShell><main className="content-page"><EmptyState title="Guided steps are unavailable" text="This recipe did not include structured cooking instructions." action={<Link className="secondary-button" to={`/recipes/${recipeId}`}>Back to recipe</Link>}/></main></AppShell>;
  }

  const step = steps[stepIndex];
  const progress = ((stepIndex + 1) / steps.length) * 100;
  const finished = stepIndex === steps.length - 1;

  return (
    <AppShell>
      <main className="cooking-page">
        <div className="cooking-topline">
          <Link className="back-link" to={`/recipes/${recipe.id}`}><Icon name="close" size={14}/>Exit cooking</Link>
          <div className="cooking-title-row">
            <h1>{recipe.title}</h1>
            <span>STEP {stepIndex + 1} OF {steps.length}</span>
          </div>
        </div>
        <div className="progress-track" aria-label={`Step ${stepIndex + 1} of ${steps.length}`}><span style={{ width: `${progress}%` }}/></div>
        <section className="cooking-layout">
          <aside className="cooking-recipe-card">
            <h2>Cooking steps</h2>
            <ol className="step-rail">
              {steps.map((item, index) => <li className={index === stepIndex ? "is-current" : index < stepIndex ? "is-complete" : ""} key={item.number}><button onClick={() => setStepIndex(index)}><span>{index < stepIndex ? <Icon name="check" size={14}/> : index + 1}</span><em><strong>Step {index + 1}</strong><small>{item.step}</small></em></button></li>)}
            </ol>
            <div className="target-dish"><p className="section-kicker">TARGET DISH</p><img src={recipe.image || "/imgs/noImageFound.png"} alt={recipe.title}/></div>
          </aside>
          <section className="cooking-step">
            <span className="step-number-badge">{stepIndex + 1}</span>
            <h2>Step {stepIndex + 1}</h2>
            <p className="cooking-step__copy">{step.step}</p>
            {(step.ingredients || []).length > 0 && (
              <div className="step-ingredients"><p className="section-kicker">FOR THIS STEP</p><small>INGREDIENTS</small><div>{step.ingredients.map((ingredient) => <span key={`${ingredient.id}-${ingredient.name}`}>{ingredient.name}</span>)}</div></div>
            )}
            {(step.equipment || []).length > 0 && <div className="equipment-note"><small>EQUIPMENT</small><div>{step.equipment.map((item) => <span key={`${item.id}-${item.name}`}><Icon name="utensils" size={13}/>{item.name}</span>)}</div></div>}
            <div className="cooking-mobile-target mobile-only"><p className="section-kicker">TARGET DISH</p><img src={recipe.image || "/imgs/noImageFound.png"} alt={recipe.title}/></div>
            {!finished && <div className="up-next"><Icon name="arrowRight" size={14}/><span>Up next: Step {stepIndex + 2} — {steps[stepIndex + 1].step}</span></div>}
            <div className="cooking-actions">
              <button className="secondary-button" onClick={() => setStepIndex((current) => Math.max(0, current - 1))} disabled={stepIndex === 0}><Icon name="arrowLeft" size={15}/>Previous step</button>
              {finished ? <Link className="primary-button" to={`/recipes/${recipe.id}`}><span>Finish cooking</span><Icon name="check" size={16}/></Link> : <button className="primary-button" onClick={() => setStepIndex((current) => Math.min(steps.length - 1, current + 1))}><span>Next step</span><Icon name="arrowRight" size={15}/></button>}
            </div>
          </section>
        </section>
      </main>
    </AppShell>
  );
}

export default CookingPage;
