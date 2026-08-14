import { describe, expect, it } from "vitest";
import { hasSearchIntent } from "./searchIntent";

describe("hasSearchIntent", () => {
  it("keeps greetings and conversation on the chat start screen", () => {
    expect(
      hasSearchIntent({
        ready: false,
        search_mode: "",
        recipe_name: "",
        ingredients: [],
      }),
    ).toBe(false);
  });

  it("opens results for a named dish", () => {
    expect(
      hasSearchIntent({
        ready: true,
        search_mode: "recipe_name",
        recipe_name: "Penne arrabbiata",
        ingredients: [],
      }),
    ).toBe(true);
  });

  it("opens results when usable ingredients are supplied", () => {
    expect(
      hasSearchIntent({
        ready: true,
        search_mode: "ingredients",
        recipe_name: "",
        ingredients: ["chicken", "rice"],
      }),
    ).toBe(true);
  });

  it("rejects inconsistent ready responses without searchable data", () => {
    expect(
      hasSearchIntent({
        ready: true,
        search_mode: "ingredients",
        recipe_name: "",
        ingredients: [],
      }),
    ).toBe(false);
  });
});
