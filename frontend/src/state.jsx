/* eslint-disable react-refresh/only-export-components */
import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useState,
} from "react";
import { ApiError, cooksyApi } from "./api/cooksyApi";
import { hasSearchIntent } from "./searchIntent";

const CooksyContext = createContext(null);
const RECENT_KEY = "cooksy-recent-searches-v2";

const emptySearch = {
  query: "",
  messages: [],
  extraction: null,
  draft: null,
  recipes: [],
  filters: {},
  meta: null,
  loading: false,
  loadingMore: false,
  error: "",
  contextStart: 0,
};

function readJson(key, fallback) {
  try {
    return JSON.parse(window.localStorage.getItem(key)) || fallback;
  } catch {
    return fallback;
  }
}

export function CooksyProvider({ children }) {
  const [user, setUser] = useState(null);
  const [authLoading, setAuthLoading] = useState(true);
  const [favorites, setFavorites] = useState([]);
  const [favoritesLoading, setFavoritesLoading] = useState(true);
  const [search, setSearch] = useState(emptySearch);
  const [recentSearches, setRecentSearches] = useState(() => readJson(RECENT_KEY, []));

  useEffect(() => {
    let active = true;
    cooksyApi
      .me()
      .then((data) => {
        if (active) setUser(data.user);
      })
      .catch((error) => {
        if (active && error.status !== 401) console.error(error);
      })
      .finally(() => {
        if (active) setAuthLoading(false);
      });

    return () => {
      active = false;
    };
  }, []);

  useEffect(() => {
    if (!user) {
      return undefined;
    }

    let active = true;
    cooksyApi
      .favorites()
      .then((data) => {
        if (active) setFavorites(data.favorites || []);
      })
      .catch((error) => console.error(error))
      .finally(() => {
        if (active) setFavoritesLoading(false);
      });

    return () => {
      active = false;
    };
  }, [user]);

  const addRecentSearch = useCallback((query) => {
    setRecentSearches((current) => {
      const next = [query, ...current.filter((item) => item !== query)].slice(0, 5);
      window.localStorage.setItem(RECENT_KEY, JSON.stringify(next));
      return next;
    });
  }, []);

  const clearRecentSearches = useCallback(() => {
    window.localStorage.removeItem(RECENT_KEY);
    setRecentSearches([]);
  }, []);

  const performSearch = useCallback(
    async (query, filters = {}, options = {}) => {
      const trimmed = query.trim();
      if (!trimmed) return null;
      const context = (
        options.resetConversation
          ? []
          : search.messages.slice(search.contextStart || 0).slice(-20)
      ).map((message) => ({
        role: message.sender === "cooksy" ? "assistant" : "user",
        text: message.text,
      }));

      setSearch((current) => ({
        ...current,
        filters,
        loading: true,
        error: "",
        contextStart: options.resetConversation ? 0 : current.contextStart,
        messages:
          options.appendMessage === false
            ? current.messages
            : options.resetConversation
              ? [{ id: crypto.randomUUID(), sender: "user", text: trimmed }]
            : [...current.messages, { id: crypto.randomUUID(), sender: "user", text: trimmed }],
      }));

      try {
        const data = await cooksyApi.search(trimmed, filters, context, options.resetConversation ? null : search.draft);
        const readyForResults = hasSearchIntent(data.extraction);

        setSearch((current) => ({
          ...current,
          query: readyForResults ? trimmed : current.query,
          // A conversational reply may replace Cooksy's draft (for example,
          // identifying a dessert by description) without actually running a
          // recipe search. Keep the last successful result set on screen until
          // the user explicitly confirms that Cooksy should search.
          recipes: readyForResults ? data.recipes || [] : current.recipes,
          extraction: readyForResults ? data.extraction || null : current.extraction,
          draft: data.extraction?.search_mode ? data.extraction : data.extraction?.reset_context ? null : current.draft,
          meta: readyForResults ? data.meta || null : current.meta,
          loading: false,
          error: "",
          messages: data.extraction?.reset_context
            ? [current.messages.at(-1), { id: crypto.randomUUID(), sender: "cooksy", text: data.message }].filter(Boolean)
            : [...current.messages, { id: crypto.randomUUID(), sender: "cooksy", text: data.message }],
          contextStart: data.extraction?.reset_context ? 0 : current.contextStart,
        }));
        if (readyForResults && options.appendMessage !== false) {
          addRecentSearch(trimmed);
        }
        return data;
      } catch (error) {
        const message = error.message || "Recipes could not be loaded. Please try again.";
        setSearch((current) => ({
          ...current,
          loading: false,
          error: message,
          messages: [
            ...current.messages,
            { id: crypto.randomUUID(), sender: "cooksy", text: message },
          ],
        }));
        throw error;
      }
    },
    [addRecentSearch, search.contextStart, search.draft, search.messages],
  );

  const loadMoreRecipes = useCallback(async () => {
    const total = Number(search.meta?.total || 0);
    if (
      search.loadingMore ||
      !search.query ||
      !search.draft ||
      (total > 0 && search.recipes.length >= total)
    ) {
      return 0;
    }

    setSearch((current) => ({ ...current, loadingMore: true, error: "" }));

    try {
      const data = await cooksyApi.search(
        search.query,
        { ...search.filters, offset: search.recipes.length },
        [],
        { ...search.draft, result_limit: 12 },
        { paginate: true },
      );
      const knownIds = new Set(search.recipes.map((recipe) => String(recipe.id)));
      const additional = (data.recipes || []).filter((recipe) => !knownIds.has(String(recipe.id)));
      setSearch((current) => {
        const currentIds = new Set(current.recipes.map((recipe) => String(recipe.id)));
        const uniqueAdditional = additional.filter((recipe) => !currentIds.has(String(recipe.id)));
        const recipes = [...current.recipes, ...uniqueAdditional];

        return {
          ...current,
          recipes,
          loadingMore: false,
          error: "",
          meta: {
            ...(current.meta || {}),
            ...(data.meta || {}),
            count: recipes.length,
          },
        };
      });
      return additional.length;
    } catch (error) {
      setSearch((current) => ({
        ...current,
        loadingMore: false,
        error: error.message || "More recipes could not be loaded. Please try again.",
      }));
      return 0;
    }
  }, [search.draft, search.filters, search.loadingMore, search.meta?.total, search.query, search.recipes]);

  const removeSearchEntity = useCallback((field, value) => {
    setSearch((current) => {
      const source = current.draft || current.extraction;
      if (!source) return current;

      const nextDraft = {
        ...source,
        ingredients: [...(source.ingredients || [])],
        dietary_constraints: [...(source.dietary_constraints || [])],
        excluded_ingredients: [...(source.excluded_ingredients || [])],
        ready: false,
        intent: "refine",
      };

      if (["ingredients", "dietary_constraints", "excluded_ingredients"].includes(field)) {
        nextDraft[field] = nextDraft[field].filter((item) => item !== value);
      } else {
        nextDraft[field] = field === "max_ready_time" ? null : "";
      }

      if (!nextDraft.recipe_name && nextDraft.ingredients.length) {
        nextDraft.search_mode = "ingredients";
      } else if (nextDraft.recipe_name) {
        nextDraft.search_mode = "recipe_name";
      } else {
        nextDraft.search_mode = "";
      }

      const nextFilters = { ...current.filters };
      const filterField = {
        meal_type: "meal_type",
        cuisine: "cuisine",
        max_ready_time: "max_ready_time",
      }[field];
      if (filterField) delete nextFilters[filterField];

      return {
        ...current,
        draft: nextDraft.search_mode ? nextDraft : null,
        extraction: nextDraft.search_mode ? nextDraft : null,
        filters: nextFilters,
        error: "",
        contextStart: current.messages.length,
        messages: current.messages,
      };
    });
  }, []);

  const clearSearch = useCallback(() => setSearch(emptySearch), []);

  const login = useCallback(async (payload) => {
    const data = await cooksyApi.login(payload);
    setUser(data.user);
    return data.user;
  }, []);

  const register = useCallback(async (payload) => {
    return cooksyApi.register(payload);
  }, []);

  const verifyEmail = useCallback(async (payload) => {
    const data = await cooksyApi.verifyEmail(payload);
    setUser(data.user);
    return data.user;
  }, []);

  const resendVerification = useCallback((email) => cooksyApi.resendVerification(email), []);

  const refreshUser = useCallback(async () => {
    const data = await cooksyApi.me();
    setUser(data.user);
    return data.user;
  }, []);

  const logout = useCallback(async () => {
    await cooksyApi.logout();
    setUser(null);
    setFavorites([]);
    setFavoritesLoading(true);
  }, []);

  const toggleFavorite = useCallback(
    async (recipe) => {
      if (!user) throw new ApiError("Sign in to save recipes.", 401);
      const existing = favorites.find((favorite) => Number(favorite.recipe_id) === Number(recipe.id));

      if (existing) {
        await cooksyApi.removeFavorite(recipe.id);
        setFavorites((current) =>
          current.filter((favorite) => Number(favorite.recipe_id) !== Number(recipe.id)),
        );
        return false;
      }

      const data = await cooksyApi.addFavorite(recipe);
      setFavorites((current) => [
        data.favorite,
        ...current.filter((favorite) => Number(favorite.recipe_id) !== Number(recipe.id)),
      ]);
      return true;
    },
    [favorites, user],
  );

  const isFavorite = useCallback(
    (recipeId) => favorites.some((favorite) => Number(favorite.recipe_id) === Number(recipeId)),
    [favorites],
  );

  const updateProfile = useCallback(async (payload) => {
    const data = await cooksyApi.updateProfile(payload);
    setUser((current) => ({
      ...current,
      name: data.profile.name,
      email: data.profile.email,
      email_verified: data.profile.email_verified,
      preferences: {
        preferred_cuisine: data.profile.preferred_cuisine,
        max_calories: data.profile.max_calories,
      },
    }));
    return data;
  }, []);

  const value = useMemo(
    () => ({
      user,
      authLoading,
      favorites: user ? favorites : [],
      favoritesLoading,
      search,
      recentSearches,
      clearRecentSearches,
      performSearch,
      loadMoreRecipes,
      removeSearchEntity,
      clearSearch,
      login,
      register,
      verifyEmail,
      resendVerification,
      refreshUser,
      logout,
      toggleFavorite,
      isFavorite,
      updateProfile,
    }),
    [
      user,
      authLoading,
      favorites,
      favoritesLoading,
      search,
      recentSearches,
      clearRecentSearches,
      performSearch,
      loadMoreRecipes,
      removeSearchEntity,
      clearSearch,
      login,
      register,
      verifyEmail,
      resendVerification,
      refreshUser,
      logout,
      toggleFavorite,
      isFavorite,
      updateProfile,
    ],
  );

  return <CooksyContext.Provider value={value}>{children}</CooksyContext.Provider>;
}

export function useCooksy() {
  const context = useContext(CooksyContext);
  if (!context) throw new Error("useCooksy must be used inside CooksyProvider");
  return context;
}
