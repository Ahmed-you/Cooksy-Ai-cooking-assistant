import { useEffect, useRef, useState } from "react";
import { useRouter } from "../router";
import { hasSearchIntent } from "../searchIntent";
import { useCooksy } from "../state";
import {
  Alert,
  AppShell,
  ChatComposer,
  ChatSidebar,
  EmptyState,
  EntityChips,
  FilterBar,
  Icon,
  RecipeGrid,
} from "../components/ui";

function greeting(name) {
  const hour = new Date().getHours();
  const time = hour < 12 ? "morning" : hour < 18 ? "afternoon" : "evening";
  return `Good ${time}${name ? `, ${name.split(" ")[0]}` : ""}.`;
}

export function HomePage() {
  const { user, performSearch, recentSearches, clearRecentSearches, clearSearch, removeSearchEntity, search } = useCooksy();
  const { navigate } = useRouter();
  const conversationRef = useRef(null);

  useEffect(() => {
    const conversation = conversationRef.current;
    if (conversation) conversation.scrollTop = conversation.scrollHeight;
  }, [search.messages, search.loading]);

  async function searchFor(message, filters = {}, options = {}) {
    try {
      const response = await performSearch(message, filters, options);
      if (hasSearchIntent(response?.extraction)) navigate("/search");
    } catch {
      // The inline conversation shows the safe API error without leaving home.
    }
  }

  const suggestions = [
    { icon: "clock", label: "Under 30 mins", query: "Surprise me with a random dinner under 30 minutes, then search for its recipes" },
    { icon: "leaf", label: "Vegetarian meals", query: "Surprise me with a vegetarian main course, then search for its recipes" },
    { icon: "chef", label: "Pantry staples only", query: "Surprise me with a meal made from common shelf-stable pantry ingredients, then search for its recipes" },
  ];

  return (
    <AppShell active="home">
      <main className="home-hero">
        <section className="home-hero__content">
          <div className="home-copy">
            <h1>{greeting(user?.name)} What would you like to cook today?</h1>
            <p className="lead">Tell me what ingredients you have or name a dish you&apos;re craving. I&apos;ll find the perfect recipes for you.</p>
            {(search.messages.length > 0 || search.loading) && (
              <div className="home-conversation-wrap"><button className="new-chat-button" type="button" onClick={clearSearch}>New chat</button><div className="home-conversation" ref={conversationRef} aria-live="polite">
                {search.messages.map((message) => (
                  <div className={`chat-message chat-message--${message.sender}`} key={message.id}>
                    {message.sender === "cooksy" && <span className="chat-avatar"><Icon name="chef" size={17}/></span>}
                    <p>{message.text}</p>
                  </div>
                ))}
                {search.loading && (
                  <div className="chat-message chat-message--cooksy">
                    <span className="chat-avatar"><Icon name="chef" size={17}/></span>
                    <p className="typing-dots" aria-label="Cooksy is replying"><span>•••</span></p>
                  </div>
                )}
              </div></div>
            )}
            <ChatComposer onSubmit={searchFor} disabled={search.loading}/>
            <EntityChips className="entity-chips--home" extraction={search.draft || search.extraction} onRemove={removeSearchEntity}/>
            <div className="prompt-section">
              <p className="section-kicker"><span className="desktop-only">TRY ASKING</span><span className="mobile-only">TRY SEARCHING FOR</span></p>
              <div className="prompt-chips">
                {suggestions.map((suggestion) => (
                  <button key={suggestion.label} onClick={() => searchFor(suggestion.query, {}, { resetConversation: true })} type="button">
                    <Icon name={suggestion.icon} size={16}/>{suggestion.label}
                  </button>
                ))}
              </div>
            </div>
            <div className="mobile-feature-card">
              <img src="/imgs/cooksy-mobile-feature.png" alt="Chef's Choice creamy pasta"/>
            </div>
            {recentSearches.length > 0 && (
              <div className="recent-section">
                <div className="recent-section__head"><p className="section-kicker">RECENT</p><button type="button" onClick={clearRecentSearches}>Clear</button></div>
                <div className="recent-list">
                  {recentSearches.slice(0, 2).map((item) => (
                    <button key={item} type="button" onClick={() => searchFor(item)}>
                      <Icon name="history" size={18}/>
                      <span className="recent-item__copy"><strong>{item}</strong><small>Searched recently</small></span>
                      <Icon className="recent-item__arrow" name="arrowRight" size={15}/>
                    </button>
                  ))}
                </div>
              </div>
            )}
          </div>
        </section>
        <div className="home-hero__image" role="img" aria-label="A warm kitchen table with a fresh bowl of pasta"/>
      </main>
    </AppShell>
  );
}

export function SearchPage() {
  const { search, performSearch, clearSearch, loadMoreRecipes, removeSearchEntity } = useCooksy();
  const [filterBusy, setFilterBusy] = useState(false);
  const [visibleRecipes, setVisibleRecipes] = useState(6);
  const { navigate } = useRouter();

  const extraction = search.extraction || {};
  const count = search.meta?.count ?? search.recipes.length;
  const title = (() => {
    if (extraction.search_mode === "ingredients" && extraction.ingredients?.length) {
      const ingredients = extraction.ingredients.slice(0, 2).join(" ");
      const quick = Number(extraction.max_ready_time) <= 30 ? "Quick " : "";
      return `${quick}${ingredients} ideas`;
    }

    if (extraction.recipe_name) return extraction.recipe_name;
    return "Recipes picked for you";
  })();

  function submit(message) {
    setVisibleRecipes(6);
    performSearch(message, search.filters).catch(() => undefined);
  }

  async function changeFilter(key, value) {
    const next = key === "clear" ? {} : { ...search.filters, [key]: value };
    if (!value && key !== "clear") delete next[key];
    if (["max_ready_time", "max_calories"].includes(key) && value) next[key] = Number(value);
    if (!search.query) return;
    setVisibleRecipes(6);
    setFilterBusy(true);
    try {
      await performSearch(search.query, next, { appendMessage: false });
    } catch {
      // The shared search state already displays the API error.
    } finally {
      setFilterBusy(false);
    }
  }

  async function showMoreRecipes() {
    if (visibleRecipes < search.recipes.length) {
      setVisibleRecipes((current) => Math.min(current + 6, search.recipes.length));
      return;
    }

    const added = await loadMoreRecipes();
    if (added > 0) setVisibleRecipes((current) => current + Math.min(6, added));
  }

  if (!search.query && !search.loading) {
    return (
      <AppShell active="home">
        <main className="content-page"><EmptyState title="Start with a cooking request" text="Tell Cooksy what you have or what you feel like eating." action={<button className="primary-button" onClick={() => navigate("/")}><span>Ask Cooksy</span><Icon name="arrowRight"/></button>}/></main>
      </AppShell>
    );
  }

  return (
    <AppShell active="home">
      <main className="results-layout">
        <header className="mobile-results-heading">
          <p className="eyebrow">RECIPES FOR YOU</p>
          <h1>{search.loading && !search.recipes.length ? "Finding your best matches..." : title}</h1>
          <span className="result-count">{count} recipes found</span>
        </header>
        <ChatSidebar search={search} onSubmit={submit} onRemoveEntity={removeSearchEntity} onNewChat={() => { clearSearch(); navigate("/"); }}/>
        <section className="results-content">
          <header className="page-heading page-heading--results">
            <div><p className="eyebrow">RECIPES FOR YOU</p><h1>{search.loading && !search.recipes.length ? "Finding your best matches..." : title}</h1></div>
            <span className="result-count">{count} recipes found</span>
          </header>
          <FilterBar filters={search.filters} onChange={changeFilter} disabled={filterBusy || search.loading}/>
          <Alert>{search.error}</Alert>
          {search.loading && !search.recipes.length ? (
            <div className="recipe-grid recipe-grid--loading">{Array.from({ length: 6 }, (_, index) => <div className="recipe-skeleton" key={index}><span/><i/><i/></div>)}</div>
          ) : search.recipes.length ? (
            <>
              <RecipeGrid recipes={search.recipes.slice(0, visibleRecipes)}/>
              {(visibleRecipes < search.recipes.length || search.recipes.length < Number(search.meta?.total || 0)) && (
                <button className="load-more-button" type="button" disabled={search.loadingMore} onClick={showMoreRecipes}>
                  {search.loadingMore ? "Loading more recipes..." : "Load more recipes"}
                </button>
              )}
            </>
          ) : (
            <EmptyState title="No close matches yet" text="Try removing a filter or describing the meal in a different way." action={<button className="secondary-button" onClick={() => { clearSearch(); navigate("/"); }}>Start a new search</button>}/>
          )}
        </section>
      </main>
    </AppShell>
  );
}

export default HomePage;
