import { expect, test } from "@playwright/test";

const user = {
  id: 7,
  name: "Alex Johnson",
  email: "alex@example.com",
  preferences: { preferred_cuisine: null, max_calories: null },
};

const recipeSummary = {
  id: 42,
  title: "Chicken Pasta",
  image: null,
  ready_in_minutes: 25,
  servings: 4,
  calories: 520,
  cuisines: ["Italian"],
};

const recipeDetail = {
  ...recipeSummary,
  summary: "A quick, comforting chicken pasta for busy evenings.",
  ingredients: [
    { id: 1, name: "chicken", original: "500g chicken", amount: 500, unit: "g" },
    { id: 2, name: "pasta", original: "400g pasta", amount: 400, unit: "g" },
  ],
  instructions: [
    { number: 1, step: "Boil the pasta until tender.", ingredients: [{ id: 2, name: "pasta" }], equipment: [{ id: 4, name: "pot" }] },
    { number: 2, step: "Cook the chicken and combine with pasta.", ingredients: [{ id: 1, name: "chicken" }], equipment: [{ id: 5, name: "skillet" }] },
  ],
  nutrition: {
    calories: { amount: 520, unit: "kcal" },
    protein: { amount: 42, unit: "g" },
    carbohydrates: { amount: 58, unit: "g" },
    fat: { amount: 24, unit: "g" },
  },
};

async function mockAnonymousApi(page) {
  await page.route("**/api/me", (route) => route.fulfill({ status: 401, contentType: "application/json", body: JSON.stringify({ message: "Unauthenticated." }) }));
  await page.route("**/sanctum/csrf-cookie", (route) => route.fulfill({ status: 204, body: "" }));
}

test("conversation stays home until Cooksy has a recipe search", async ({ page }) => {
  await mockAnonymousApi(page);
  await page.route("**/api/search", async (route) => {
    const { message } = route.request().postDataJSON();
    const conversational = message === "Hello";
    await route.fulfill({
      contentType: "application/json",
      body: JSON.stringify(conversational ? {
        message: "Hi there! What would you like to cook today?",
        extraction: { recipe_name: "", ingredients: [], ready: false, search_mode: "" },
        recipes: [],
        meta: { count: 0, total: 0 },
      } : {
        message: "Here are some chicken pasta recipes.",
        extraction: { recipe_name: "Chicken pasta", ingredients: [], ready: true, search_mode: "recipe_name" },
        recipes: [recipeSummary, { ...recipeSummary, id: 43, title: "Tomato Chicken Pasta" }],
        meta: { count: 2, total: 2 },
      }),
    });
  });

  await page.goto("/");
  await page.evaluate(() => document.fonts.ready);
  await expect(page).toHaveScreenshot("chat-start.png", { fullPage: true, animations: "disabled" });

  const composer = page.getByRole("textbox", { name: /e\.g\. I have chicken/ });
  await composer.fill("Hello");
  await page.getByRole("button", { name: "Send message" }).click();
  await expect(page).toHaveURL(/\/$/);
  await expect(page.getByText("Hi there! What would you like to cook today?")).toBeVisible();

  await composer.fill("Find chicken pasta recipes");
  await page.getByRole("button", { name: "Send message" }).click();
  await expect(page).toHaveURL(/\/search$/);
  await expect(page.getByRole("heading", { name: "Chicken pasta", exact: true })).toBeVisible();
  await expect(page.locator(".recipe-card")).toHaveCount(2);
  await expect(page).toHaveScreenshot("search-results.png", { fullPage: true, animations: "disabled" });
});

test("recipe details open guided cooking and advance steps", async ({ page }) => {
  await mockAnonymousApi(page);
  await page.route("**/api/recipes/42", (route) => route.fulfill({ contentType: "application/json", body: JSON.stringify({ recipe: recipeDetail }) }));

  await page.goto("/recipes/42");
  await expect(page.getByRole("heading", { name: "Chicken Pasta", exact: true })).toBeVisible();
  await page.getByRole("button", { name: "Start cooking" }).click();
  await expect(page).toHaveURL(/\/recipes\/42\/cook$/);
  await expect(page.getByRole("heading", { name: "Step 1" })).toBeVisible();
  await page.getByRole("button", { name: "Next step" }).click();
  await expect(page.getByRole("heading", { name: "Step 2" })).toBeVisible();
  await expect(page.getByRole("link", { name: "Finish cooking" })).toBeVisible();
});

test("login unlocks favorites and profile preferences", async ({ page }) => {
  let loggedIn = false;
  await page.route("**/sanctum/csrf-cookie", (route) => route.fulfill({ status: 204, body: "" }));
  await page.route("**/api/me", (route) => route.fulfill(loggedIn
    ? { contentType: "application/json", body: JSON.stringify({ user }) }
    : { status: 401, contentType: "application/json", body: JSON.stringify({ message: "Unauthenticated." }) }));
  await page.route("**/api/login", (route) => {
    loggedIn = true;
    return route.fulfill({ contentType: "application/json", body: JSON.stringify({ user }) });
  });
  await page.route("**/api/logout", (route) => {
    loggedIn = false;
    return route.fulfill({ contentType: "application/json", body: JSON.stringify({ message: "Signed out." }) });
  });
  await page.route("**/api/favorites", (route) => route.fulfill({ contentType: "application/json", body: JSON.stringify({ favorites: [{ recipe_id: 42, title: "Chicken Pasta", image: null }] }) }));
  await page.route("**/api/profile", async (route) => {
    const payload = route.request().method() === "PUT" ? route.request().postDataJSON() : {};
    return route.fulfill({ contentType: "application/json", body: JSON.stringify({ profile: { name: user.name, email: user.email, preferred_cuisine: payload.preferred_cuisine ?? null, max_calories: payload.max_calories ?? null } }) });
  });

  await page.goto("/favorites");
  await expect(page).toHaveURL(/\/login\?returnTo=/);
  await page.getByRole("textbox", { name: "Email address" }).fill("alex@example.com");
  await page.getByRole("textbox", { name: "Password" }).fill("Cooksy123");
  await page.getByRole("button", { name: "Sign in" }).click();
  await expect(page).toHaveURL(/\/favorites$/);
  await expect(page.getByRole("heading", { name: "Chicken Pasta" })).toBeVisible();

  await page.getByRole("link", { name: "Profile" }).click();
  await expect(page.getByRole("heading", { name: "Profile & settings" })).toBeVisible();
  await page.getByRole("combobox", { name: "Preferred cuisine" }).selectOption("Italian");
  await page.getByRole("combobox", { name: "Maximum calories per serving" }).selectOption("600");
  await page.getByRole("button", { name: "Save preferences" }).click();
  await expect(page.getByText("Your Cooksy profile is up to date.")).toBeVisible();

  await page.getByRole("button", { name: "Log out" }).click();
  await expect(page).toHaveURL(/\/$/);
});

test("registration requires the emailed verification code", async ({ page }) => {
  let verified = false;
  await page.route("**/sanctum/csrf-cookie", (route) => route.fulfill({ status: 204, body: "" }));
  await page.route("**/api/me", (route) => route.fulfill(verified
    ? { contentType: "application/json", body: JSON.stringify({ user }) }
    : { status: 401, contentType: "application/json", body: JSON.stringify({ message: "Unauthenticated." }) }));
  await page.route("**/api/register", (route) => route.fulfill({
    status: 201,
    contentType: "application/json",
    body: JSON.stringify({
      message: "We sent a six-digit verification code to your email address.",
      verification_required: true,
      email: "alex@example.com",
    }),
  }));
  await page.route("**/api/email/verify", async (route) => {
    const payload = route.request().postDataJSON();
    verified = payload.email === "alex@example.com" && payload.code === "123456";
    return route.fulfill(verified
      ? { contentType: "application/json", body: JSON.stringify({ message: "Verified.", user }) }
      : { status: 422, contentType: "application/json", body: JSON.stringify({ message: "Invalid code.", errors: { code: ["The verification code is incorrect."] } }) });
  });

  await page.goto("/register");
  await expect(page.getByRole("button", { name: "Continue with Google" })).toBeVisible();
  await page.getByLabel("Full name").fill("Alex Johnson");
  await page.getByLabel("Email address").fill("alex@example.com");
  await page.getByLabel("Password", { exact: true }).fill("Cooksy123");
  await page.getByLabel("Confirm password").fill("Cooksy123");
  await page.getByRole("button", { name: "Create account" }).click();

  await expect(page).toHaveURL(/\/verify-email\?email=alex%40example.com/);
  await page.getByRole("textbox", { name: "Verification code" }).fill("123456");
  await page.getByRole("button", { name: "Verify email" }).click();

  await expect(page).toHaveURL(/\/$/);
  await expect(page.locator('a[href="/profile"]')).toHaveCount(2);
});
