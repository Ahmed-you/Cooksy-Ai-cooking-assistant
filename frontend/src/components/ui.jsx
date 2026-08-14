import { useEffect, useRef, useState } from "react";
import { Link, useRouter } from "../router";
import { useCooksy } from "../state";

const iconPaths = {
  home: <><path d="M3 11.5 12 4l9 7.5"/><path d="M5.5 10v10h13V10"/><path d="M9.5 20v-6h5v6"/></>,
  heart: <path d="M20.8 5.8a5.5 5.5 0 0 0-7.8 0L12 6.9l-1.1-1.1a5.5 5.5 0 0 0-7.8 7.8L12 22l8.9-8.4a5.5 5.5 0 0 0-.1-7.8Z"/>,
  user: <><circle cx="12" cy="8" r="4"/><path d="M4.5 21a7.5 7.5 0 0 1 15 0"/></>,
  clock: <><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3.5 2"/></>,
  history: <><path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l3 2"/></>,
  arrowRight: <><path d="M5 12h14"/><path d="m14 7 5 5-5 5"/></>,
  arrowLeft: <><path d="M19 12H5"/><path d="m10 7-5 5 5 5"/></>,
  search: <><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></>,
  leaf: <><path d="M20 4C11 4 6 8 6 14c0 3 2 5 5 5 6 0 9-7 9-15Z"/><path d="M4 21c2-6 7-9 12-12"/></>,
  chef: <><path d="M7 10a4 4 0 1 1 2-7.5A4.5 4.5 0 0 1 17 5a3.5 3.5 0 0 1 0 7H7Z"/><path d="M7 10v10h10V10M9 16h6"/></>,
  utensils: <><path d="M7 3v8M4 3v5a3 3 0 0 0 6 0V3M7 11v10"/><path d="M17 3v18M17 3c3 2 3 7 0 9"/></>,
  servings: <><circle cx="9" cy="8" r="3"/><circle cx="17" cy="9" r="2.5"/><path d="M3 20a6 6 0 0 1 12 0M14 15a5 5 0 0 1 7 5"/></>,
  calories: <path d="M13 2c1 5-3 6-1 10 1-2 3-3 5-3 2 2 3 4 3 6a8 8 0 1 1-16 0c0-4 2-7 6-10 0 3 1 5 3 6 1-3 0-5 0-9Z"/>,
  sparkle: <><path d="m12 3 1.3 4.7L18 9l-4.7 1.3L12 15l-1.3-4.7L6 9l4.7-1.3L12 3Z"/><path d="m19 16 .7 2.3L22 19l-2.3.7L19 22l-.7-2.3L16 19l2.3-.7L19 16Z"/></>,
  close: <><path d="m6 6 12 12M18 6 6 18"/></>,
  logout: <><path d="M10 4H5v16h5M14 8l4 4-4 4M18 12H9"/></>,
  check: <path d="m5 12 4 4L19 6"/>,
  mail: <><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m4 7 8 6 8-6"/></>,
  lock: <><rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></>,
  mic: <><rect x="9" y="3" width="6" height="11" rx="3"/><path d="M6 11a6 6 0 0 0 12 0M12 17v4M9 21h6"/></>,
};

export function Icon({ name, size = 20, filled = false, className = "" }) {
  return (
    <svg
      aria-hidden="true"
      className={className}
      width={size}
      height={size}
      viewBox="0 0 24 24"
      fill={filled ? "currentColor" : "none"}
      stroke="currentColor"
      strokeWidth="1.7"
      strokeLinecap="round"
      strokeLinejoin="round"
    >
      {iconPaths[name] || iconPaths.sparkle}
    </svg>
  );
}

export function Logo() {
  return (
    <Link to="/" className="brand" aria-label="Cooksy home">
      <img src="/imgs/cooksy-logo-mark.png" alt="" />
      <span>ooksy</span>
    </Link>
  );
}

export function AppShell({ children, bare = false, active = "" }) {
  const { pathname } = useRouter();
  const { user } = useCooksy();
  const homeActive = active === "home" || pathname === "/" || pathname === "/search";
  const favoritesActive = active === "favorites" || pathname === "/favorites";

  return (
    <div className={`app-shell ${bare ? "app-shell--bare" : ""}`}>
      <header className="topbar">
        <Logo />
        {!bare && (
          <nav className="desktop-nav" aria-label="Primary navigation">
            <Link className={homeActive ? "is-active" : ""} to="/">Home</Link>
            <Link className={favoritesActive ? "is-active" : ""} to="/favorites">Favorites</Link>
          </nav>
        )}
        <div className="topbar__actions">
          {!bare && (
            <Link className={`icon-button ${user?.avatar ? "icon-button--avatar" : ""}`} to={user ? "/profile" : "/login"} aria-label={user ? "Open profile" : "Sign in"}>
              {user?.avatar
                ? <img src={user.avatar} alt={`${user.name}'s profile`} referrerPolicy="no-referrer"/>
                : <Icon name="user" size={18} />}
            </Link>
          )}
        </div>
      </header>
      {children}
      {!bare && (
        <nav className="mobile-nav" aria-label="Mobile navigation">
          <Link className={homeActive ? "is-active" : ""} to="/"><Icon name="home"/><span>Home</span></Link>
          <Link className={favoritesActive ? "is-active" : ""} to="/favorites"><Icon name="heart"/><span>Favorites</span></Link>
          <Link className={pathname === "/profile" ? "is-active" : ""} to={user ? "/profile" : "/login"}>{user?.avatar ? <img className="mobile-nav__avatar" src={user.avatar} alt="" referrerPolicy="no-referrer"/> : <Icon name="user"/>}<span>Profile</span></Link>
        </nav>
      )}
    </div>
  );
}

export function Protected({ children }) {
  const { user, authLoading } = useCooksy();
  const { pathname, navigate } = useRouter();

  useEffect(() => {
    if (!authLoading && !user) {
      navigate(`/login?returnTo=${encodeURIComponent(pathname)}`, { replace: true });
    } else if (!authLoading && user?.email_verified === false) {
      navigate(`/verify-email?email=${encodeURIComponent(user.email)}&returnTo=${encodeURIComponent(pathname)}`, { replace: true });
    }
  }, [authLoading, navigate, pathname, user]);

  if (authLoading || !user || user.email_verified === false) return <PageLoading label="Preparing your account..." />;
  return children;
}

export function PageLoading({ label = "Loading..." }) {
  return <div className="page-state" role="status"><span className="loader"/><p>{label}</p></div>;
}

export function EmptyState({ icon = "chef", title, text, action }) {
  return (
    <div className="empty-state">
      <span className="empty-state__icon"><Icon name={icon} size={30}/></span>
      <h2>{title}</h2>
      <p>{text}</p>
      {action}
    </div>
  );
}

export function Alert({ children, type = "error" }) {
  if (!children) return null;
  return <div className={`alert alert--${type}`} role={type === "error" ? "alert" : "status"}>{children}</div>;
}

export function ChatComposer({ onSubmit, disabled, compact = false, initialValue = "", placeholder }) {
  const [value, setValue] = useState(initialValue);

  function submit(event) {
    event.preventDefault();
    const message = value.trim();
    if (!message || disabled) return;
    onSubmit(message);
    setValue("");
  }

  function handleKeyDown(event) {
    if (event.key !== "Enter" || event.shiftKey || event.nativeEvent.isComposing) return;
    event.preventDefault();
    event.currentTarget.form?.requestSubmit();
  }

  return (
    <form className={`chat-composer ${compact ? "chat-composer--compact" : ""}`} onSubmit={submit}>
      {compact ? (
        <input value={value} onChange={(event) => setValue(event.target.value)} placeholder={placeholder || "Add or change something..."} disabled={disabled}/>
      ) : (
        <textarea value={value} onChange={(event) => setValue(event.target.value)} onKeyDown={handleKeyDown} placeholder={placeholder || "e.g. I have chicken, rice, and broccoli. Quick dinner ideas?"} disabled={disabled}/>
      )}
      {!compact && <span className="composer-mic"><Icon name="mic" size={18}/></span>}
      <button className={compact ? "composer-send" : "primary-button"} type="submit" disabled={disabled || !value.trim()}>
        {!compact && <span>{disabled ? "Cooksy is replying..." : "Send message"}</span>}
        <Icon className={compact ? "" : "composer-desktop-icon"} name="arrowRight" size={compact ? 18 : 17}/>
        {!compact && <Icon className="composer-mobile-icon" name="arrowRight" size={18}/>}
      </button>
    </form>
  );
}

export function FavoriteButton({ recipe, className = "" }) {
  const { user, isFavorite, toggleFavorite } = useCooksy();
  const { pathname, navigate } = useRouter();
  const id = recipe.id ?? recipe.recipe_id;
  const active = isFavorite(id);
  const [busy, setBusy] = useState(false);

  async function toggle(event) {
    event.preventDefault();
    event.stopPropagation();
    if (!user) {
      navigate(`/login?returnTo=${encodeURIComponent(pathname)}`);
      return;
    }
    setBusy(true);
    try {
      await toggleFavorite({ ...recipe, id });
    } finally {
      setBusy(false);
    }
  }

  return (
    <button className={`favorite-button ${active ? "is-active" : ""} ${className}`} onClick={toggle} disabled={busy} aria-label={active ? "Remove from favorites" : "Save to favorites"}>
      <Icon name="heart" filled={active} />
      {className.includes("favorite-button--labeled") && <span>{active ? "Saved recipe" : "Save recipe"}</span>}
    </button>
  );
}

export function RecipeCard({ recipe, variant = "search" }) {
  const id = recipe.id ?? recipe.recipe_id;
  const ready = recipe.ready_in_minutes ?? recipe.readyInMinutes;
  const calories = recipe.calories;
  const cuisine = recipe.cuisines?.[0] || "International";

  return (
    <article className="recipe-card">
      <Link className="recipe-card__image" to={`/recipes/${id}`}>
        <img src={recipe.image || "/imgs/noImageFound.png"} alt={recipe.title} onError={(event) => { event.currentTarget.src = "/imgs/noImageFound.png"; }}/>
      </Link>
      <FavoriteButton recipe={{ ...recipe, id }}/>
      <div className="recipe-card__body">
        <Link to={`/recipes/${id}`}><h3>{recipe.title}</h3></Link>
        <div className="recipe-card__meta">
          <span><Icon name="clock" size={16}/>{ready ? `${ready} min` : "Flexible"}</span>
          <span><Icon name="calories" size={16}/>{calories ? `${Math.round(calories)} cal` : "Nutrition varies"}</span>
          {variant === "favorite" && <span><Icon name="servings" size={16}/>{recipe.servings ? `${recipe.servings} servings` : "Servings vary"}</span>}
        </div>
        {variant !== "favorite" && <span className="recipe-card__cuisine"><Icon name="utensils" size={13}/>{cuisine}</span>}
      </div>
    </article>
  );
}

export function RecipeGrid({ recipes, variant = "search" }) {
  return <div className={`recipe-grid recipe-grid--${variant}`}>{recipes.map((recipe) => <RecipeCard key={recipe.id ?? recipe.recipe_id} recipe={recipe} variant={variant}/>)}</div>;
}

export function EntityChips({ extraction, onRemove, className = "" }) {
  if (!extraction) return null;
  const entities = [
    ...(extraction.recipe_name ? [{ field: "recipe_name", value: extraction.recipe_name, label: extraction.recipe_name }] : []),
    ...(extraction.ingredients || []).map((value) => ({ field: "ingredients", value, label: value })),
    ...(extraction.meal_type ? [{ field: "meal_type", value: extraction.meal_type, label: extraction.meal_type }] : []),
    ...(extraction.cuisine ? [{ field: "cuisine", value: extraction.cuisine, label: extraction.cuisine }] : []),
    ...(extraction.dietary_constraints || []).map((value) => ({ field: "dietary_constraints", value, label: value })),
    ...(extraction.excluded_ingredients || []).map((value) => ({ field: "excluded_ingredients", value, label: `No ${value}` })),
    ...(extraction.max_ready_time ? [{ field: "max_ready_time", value: extraction.max_ready_time, label: `Under ${extraction.max_ready_time} min` }] : []),
  ];
  if (!entities.length) return null;
  return (
    <div className={`entity-chips ${className}`.trim()}>
      <small className="entity-chips__label">Cooksy remembers:</small>
      {entities.slice(0, 10).map((entity) => (
        <span key={`${entity.field}-${entity.value}`}>
          {entity.label}
          {onRemove && (
            <button
              type="button"
              aria-label={`Remove ${entity.label}`}
              title={`Remove ${entity.label}`}
              onClick={() => onRemove(entity.field, entity.value, entity.label)}
            >
              <Icon name="close" size={11}/>
            </button>
          )}
        </span>
      ))}
    </div>
  );
}

export function ChatSidebar({ search, onSubmit, onNewChat, onRemoveEntity }) {
  const historyRef = useRef(null);

  useEffect(() => {
    const history = historyRef.current;
    if (history) history.scrollTop = history.scrollHeight;
  }, [search.messages, search.loading]);

  return (
    <aside className="chat-sidebar">
      <div className="chat-sidebar__header"><h2>Your cooking request</h2><button type="button" onClick={onNewChat}>New chat</button></div>
      <div className="chat-history" ref={historyRef} aria-live="polite">
        {search.messages.map((message) => (
          <div className={`chat-message chat-message--${message.sender}`} key={message.id}>
            {message.sender === "cooksy" && <span className="chat-avatar"><Icon name="chef" size={16}/></span>}
            <p>{message.text}</p>
          </div>
        ))}
        {search.loading && <div className="chat-message chat-message--cooksy"><span className="chat-avatar"><Icon name="chef" size={16}/></span><p className="typing-dots">Cooking up matches<span>...</span></p></div>}
      </div>
      <EntityChips extraction={search.draft || search.extraction} onRemove={onRemoveEntity}/>
      <div className="chat-sidebar__composer"><ChatComposer compact disabled={search.loading} onSubmit={onSubmit}/></div>
    </aside>
  );
}

export function FilterBar({ filters, onChange, disabled }) {
  const fields = [
    { key: "meal_type", label: "Meal type", options: ["breakfast", "main course", "dessert", "snack"] },
    { key: "cuisine", label: "Cuisine", options: ["Italian", "Mediterranean", "Middle Eastern", "Asian", "American"] },
    { key: "max_ready_time", label: "Preparation time", options: [["20", "Under 20 min"], ["30", "Under 30 min"], ["60", "Under 1 hour"]] },
    { key: "max_calories", label: "Calories", options: [["400", "Under 400 cal"], ["600", "Under 600 cal"], ["800", "Under 800 cal"]] },
  ];

  return (
    <div className="filter-bar" aria-label="Recipe filters">
      {fields.map((field) => (
        <label className="filter-select" key={field.key}>
          <span className="sr-only">{field.label}</span>
          <select disabled={disabled} value={filters[field.key] || ""} onChange={(event) => onChange(field.key, event.target.value)}>
            <option value="">{field.label}</option>
            {field.options.map((option) => {
              const [value, label] = Array.isArray(option) ? option : [option, option];
              return <option key={value} value={value}>{label}</option>;
            })}
          </select>
        </label>
      ))}
      {Object.keys(filters).length > 0 && <button className="text-button" type="button" onClick={() => onChange("clear", "")} disabled={disabled}>Clear all</button>}
    </div>
  );
}
