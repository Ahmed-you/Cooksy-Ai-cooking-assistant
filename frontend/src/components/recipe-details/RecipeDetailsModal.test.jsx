import { fireEvent, render, screen } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { RouterProvider } from "../../router";
import { RecipePage } from "./RecipeDetailsModal";

const recipeRequest = vi.hoisted(() => vi.fn());

vi.mock("../../api/cooksyApi", () => ({
  cooksyApi: { recipe: recipeRequest },
}));

vi.mock("../../state", () => ({
  useCooksy: () => ({
    user: null,
    isFavorite: () => false,
    toggleFavorite: vi.fn(),
  }),
}));

describe("recipe details", () => {
  beforeEach(() => {
    recipeRequest.mockResolvedValue({
      recipe: {
        id: 42,
        title: "Test Pasta",
        servings: 2,
        ingredients: [{ id: 1, name: "pasta", amount: 2, unit: "cups" }],
        instructions: [{ number: 1, step: "Boil the pasta.", ingredients: [], equipment: [] }],
        nutrition: {},
      },
    });
  });

  it("rescales ingredient amounts when servings change", async () => {
    render(<RouterProvider><RecipePage recipeId={42}/></RouterProvider>);

    expect(await screen.findByText("2 cups pasta")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Increase servings" }));
    expect(screen.getByText("3 cups pasta")).toBeInTheDocument();
    expect(screen.getByText("3", { selector: ".serving-control span" })).toBeInTheDocument();
  });

  it("uses ingredient checkboxes as a preparation checklist", async () => {
    render(<RouterProvider><RecipePage recipeId={42}/></RouterProvider>);

    expect(await screen.findByText("Check off ingredients as you gather them.")).toBeInTheDocument();
    const checkbox = screen.getByRole("checkbox");
    fireEvent.click(checkbox);

    expect(checkbox).toBeChecked();
    expect(checkbox.closest("label")).toHaveClass("is-checked");
  });
});
