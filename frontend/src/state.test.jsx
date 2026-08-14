import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { CooksyProvider, useCooksy } from "./state";

const api = vi.hoisted(() => ({
  me: vi.fn(),
  search: vi.fn(),
}));

vi.mock("./api/cooksyApi", () => ({
  ApiError: class ApiError extends Error {},
  cooksyApi: api,
}));

function SearchStateHarness() {
  const { search, performSearch } = useCooksy();

  return (
    <>
      <button type="button" onClick={() => void performSearch("Quick pasta cheese ideas")}>
        Initial search
      </button>
      <button
        type="button"
        onClick={() =>
          void performSearch(
            "there is a dessert that i cannot remember; it is creamy with melted sugar on top",
          )
        }
      >
        Ask Cooksy
      </button>
      <button type="button" onClick={() => void performSearch("Yes plz")}>
        Confirm search
      </button>
      <output data-testid="search-state">{JSON.stringify(search)}</output>
    </>
  );
}

function currentSearchState() {
  return JSON.parse(screen.getByTestId("search-state").textContent);
}

describe("Cooksy search state", () => {
  beforeEach(() => {
    api.me.mockReset().mockResolvedValue({ user: null });
    api.search.mockReset();
    window.localStorage.clear();
  });

  it("keeps the last recipe results while Cooksy only suggests a new dish", async () => {
    const pastaRecipes = [
      { id: 10, title: "Creamy Tomato Pasta" },
      { id: 11, title: "Garlic Cheese Pasta" },
    ];
    const cremeBruleeRecipes = [{ id: 20, title: "Classic Crème Brûlée" }];

    api.search
      .mockResolvedValueOnce({
        message: "I found pasta recipes for you.",
        extraction: {
          ready: true,
          search_mode: "recipe_name",
          recipe_name: "pasta",
          ingredients: [],
        },
        recipes: pastaRecipes,
        meta: { total: 96, count: 2 },
      })
      .mockResolvedValueOnce({
        message: "That sounds like Crème brûlée! Would you like to search for recipes for it?",
        extraction: {
          ready: false,
          intent: "refine",
          reset_context: true,
          search_mode: "recipe_name",
          recipe_name: "Crème brûlée",
          ingredients: [],
        },
        recipes: [],
        meta: null,
      })
      .mockResolvedValueOnce({
        message: "Searching for Crème brûlée recipes now!",
        extraction: {
          ready: true,
          intent: "search",
          search_mode: "recipe_name",
          recipe_name: "Crème brûlée",
          ingredients: [],
        },
        recipes: cremeBruleeRecipes,
        meta: { total: 8, count: 1 },
      });

    render(
      <CooksyProvider>
        <SearchStateHarness />
      </CooksyProvider>,
    );

    fireEvent.click(screen.getByRole("button", { name: "Initial search" }));
    await waitFor(() => expect(currentSearchState().recipes).toEqual(pastaRecipes));

    fireEvent.click(screen.getByRole("button", { name: "Ask Cooksy" }));
    await waitFor(() => expect(currentSearchState().draft?.recipe_name).toBe("Crème brûlée"));

    const conversationalState = currentSearchState();
    expect(conversationalState.query).toBe("Quick pasta cheese ideas");
    expect(conversationalState.recipes).toEqual(pastaRecipes);
    expect(conversationalState.meta).toEqual({ total: 96, count: 2 });
    expect(conversationalState.extraction.recipe_name).toBe("pasta");

    fireEvent.click(screen.getByRole("button", { name: "Confirm search" }));
    await waitFor(() => expect(currentSearchState().recipes).toEqual(cremeBruleeRecipes));

    const confirmedState = currentSearchState();
    expect(confirmedState.query).toBe("Yes plz");
    expect(confirmedState.extraction.recipe_name).toBe("Crème brûlée");
    expect(confirmedState.meta).toEqual({ total: 8, count: 1 });
  });
});
