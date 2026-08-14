import { RouterProvider, useRouter, Link } from "./router";
import { CooksyProvider } from "./state";
import { HomePage, SearchPage } from "./pages/ChatPage";
import { RecipePage } from "./components/recipe-details/RecipeDetailsModal";
import { CookingPage } from "./components/cooking/CookingInstructionsModal";
import { FavoritesPage } from "./components/recipes/RecipeGrid";
import { GoogleCompletePage, LoginPage, ProfilePage, RegisterPage, VerifyEmailPage } from "./components/chat/ChatInput";
import { AppShell, EmptyState, Icon, Protected } from "./components/ui";

function Routes() {
  const { pathname } = useRouter();
  const cookingMatch = pathname.match(/^\/recipes\/(\d+)\/cook\/?$/);
  const recipeMatch = pathname.match(/^\/recipes\/(\d+)\/?$/);

  if (pathname === "/") return <HomePage />;
  if (pathname === "/search") return <SearchPage />;
  if (cookingMatch) return <CookingPage recipeId={Number(cookingMatch[1])}/>;
  if (recipeMatch) return <RecipePage recipeId={Number(recipeMatch[1])}/>;
  if (pathname === "/favorites") return <Protected><FavoritesPage /></Protected>;
  if (pathname === "/login") return <LoginPage />;
  if (pathname === "/register") return <RegisterPage />;
  if (pathname === "/verify-email") return <VerifyEmailPage />;
  if (pathname === "/auth/google/complete") return <GoogleCompletePage />;
  if (pathname === "/profile") return <Protected><ProfilePage /></Protected>;

  return (
    <AppShell>
      <main className="content-page">
        <EmptyState title="This page is not on the menu" text="The page you requested could not be found." action={<Link className="primary-button" to="/"><span>Back home</span><Icon name="arrowRight"/></Link>}/>
      </main>
    </AppShell>
  );
}

function App() {
  return (
    <RouterProvider>
      <CooksyProvider>
        <Routes />
      </CooksyProvider>
    </RouterProvider>
  );
}

export default App;
