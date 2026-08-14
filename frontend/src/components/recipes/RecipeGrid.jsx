import { Link } from "../../router";
import { useCooksy } from "../../state";
import { AppShell, EmptyState, Icon, PageLoading, RecipeGrid } from "../ui";

export function FavoritesPage() {
  const { favorites, favoritesLoading } = useCooksy();
  const recipes = favorites.map((favorite) => ({
    id: favorite.recipe_id,
    recipe_id: favorite.recipe_id,
    title: favorite.title,
    image: favorite.image,
  }));

  if (favoritesLoading) return <AppShell active="favorites"><PageLoading label="Opening your saved recipes..."/></AppShell>;

  return (
    <AppShell active="favorites">
      <main className="favorites-page">
        <header className="page-heading favorites-heading">
          <div><p className="eyebrow">YOUR COLLECTION</p><h1>Saved recipes</h1><p>Your favorite recipes, ready whenever you want to cook.</p></div>
          <span className="favorites-count"><Icon name="heart" filled size={15}/>{favorites.length} saved</span>
        </header>
        {recipes.length ? (
          <RecipeGrid recipes={recipes} variant="favorite"/>
        ) : (
          <EmptyState
            icon="heart"
            title="Your cookbook is waiting"
            text="Save recipes from search results or recipe details and they will appear here."
            action={<Link className="primary-button" to="/"><span>Find recipes</span><Icon name="arrowRight"/></Link>}
          />
        )}
      </main>
    </AppShell>
  );
}

export default FavoritesPage;
