import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { RouterProvider } from "../../router";
import { CookingPage } from "./CookingInstructionsModal";

const recipeRequest = vi.hoisted(() => vi.fn());

vi.mock("../../api/cooksyApi", () => ({
  cooksyApi: { recipe: recipeRequest },
}));

vi.mock("../../state", () => ({
  useCooksy: () => ({ user: null }),
}));

describe("guided cooking", () => {
  beforeEach(() => {
    recipeRequest.mockResolvedValue({
      recipe: {
        id: 42,
        title: "Test Pasta",
        image: null,
        instructions: [
          { number: 1, step: "Boil the pasta.", ingredients: [{ id: 1, name: "pasta" }], equipment: [] },
          { number: 2, step: "Stir in the sauce.", ingredients: [{ id: 2, name: "sauce" }], equipment: [{ id: 3, name: "pan" }] },
        ],
      },
    });
  });

  it("moves through steps and updates progress", async () => {
    render(<RouterProvider><CookingPage recipeId={42}/></RouterProvider>);

    expect(await screen.findByRole("heading", { name: "Step 1" })).toBeInTheDocument();
    expect(screen.getByLabelText("Step 1 of 2")).toBeInTheDocument();

    fireEvent.click(screen.getByRole("button", { name: "Next step" }));

    await waitFor(() => expect(screen.getByRole("heading", { name: "Step 2" })).toBeInTheDocument());
    expect(screen.getByLabelText("Step 2 of 2")).toBeInTheDocument();
    expect(screen.getByText("pan")).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "Finish cooking" })).toBeInTheDocument();
  });
});
