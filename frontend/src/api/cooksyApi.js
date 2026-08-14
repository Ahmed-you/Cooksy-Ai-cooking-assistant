const configuredUrl = (import.meta.env.VITE_API_URL || "").replace(/\/$/, "");
const API_ROOT = configuredUrl.endsWith("/api")
  ? configuredUrl
  : `${configuredUrl}/api`;
const API_ORIGIN = API_ROOT.slice(0, -4);
const AUTH_ORIGIN = (import.meta.env.VITE_AUTH_URL ||
  (import.meta.env.DEV ? "http://127.0.0.1:8000" : API_ORIGIN)
).replace(/\/$/, "");

export class ApiError extends Error {
  constructor(message, status, errors = {}, details = {}) {
    super(message);
    this.name = "ApiError";
    this.status = status;
    this.errors = errors;
    this.code = details.code;
    this.verificationRequired = Boolean(details.verification_required);
    this.email = details.email;
    this.retryAfter = details.retry_after;
  }
}

function csrfToken() {
  const cookie = document.cookie
    .split("; ")
    .find((entry) => entry.startsWith("XSRF-TOKEN="));

  return cookie ? decodeURIComponent(cookie.split("=").slice(1).join("=")) : "";
}

async function ensureCsrfCookie() {
  await fetch(`${API_ORIGIN}/sanctum/csrf-cookie`, {
    credentials: "include",
    headers: { Accept: "application/json" },
  });
}

async function request(path, options = {}) {
  const method = (options.method || "GET").toUpperCase();

  if (!["GET", "HEAD"].includes(method)) {
    await ensureCsrfCookie();
  }

  const token = csrfToken();
  const headers = {
    Accept: "application/json",
    ...(options.body ? { "Content-Type": "application/json" } : {}),
    ...(token ? { "X-XSRF-TOKEN": token } : {}),
    ...options.headers,
  };

  const response = await fetch(`${API_ROOT}${path}`, {
    ...options,
    method,
    credentials: "include",
    headers,
    body:
      options.body && typeof options.body !== "string"
        ? JSON.stringify(options.body)
        : options.body,
  });

  const data = response.status === 204 ? {} : await response.json().catch(() => ({}));

  if (!response.ok) {
    throw new ApiError(
      data.message || "Something went wrong. Please try again.",
      response.status,
      data.errors || {},
      data,
    );
  }

  return data;
}

export const cooksyApi = {
  register: (payload) => request("/register", { method: "POST", body: payload }),
  login: (payload) => request("/login", { method: "POST", body: payload }),
  verifyEmail: (payload) => request("/email/verify", { method: "POST", body: payload }),
  resendVerification: (email) => request("/email/resend", { method: "POST", body: { email } }),
  googleRedirectUrl: (returnTo = "/") => `${AUTH_ORIGIN}/auth/google/redirect?returnTo=${encodeURIComponent(returnTo)}`,
  logout: () => request("/logout", { method: "POST" }),
  me: () => request("/me"),
  search: (message, filters = {}, context = [], draft = null, options = {}) =>
    request("/search", {
      method: "POST",
      body: {
        message,
        filters,
        context,
        draft,
        paginate: Boolean(options.paginate),
      },
    }),
  recipe: (id) => request(`/recipes/${id}`),
  favorites: () => request("/favorites"),
  addFavorite: (recipe) =>
    request("/favorites", {
      method: "POST",
      body: {
        recipe_id: recipe.id,
        title: recipe.title,
        image: recipe.image || null,
      },
    }),
  removeFavorite: (recipeId) =>
    request(`/favorites/${recipeId}`, { method: "DELETE" }),
  profile: () => request("/profile"),
  updateProfile: (payload) => request("/profile", { method: "PUT", body: payload }),
  recentSearches: () => request("/recent-searches"),
};

export async function findRecipes(textInput) {
  return cooksyApi.search(textInput);
}
