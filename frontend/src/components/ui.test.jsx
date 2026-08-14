import { fireEvent, render, screen } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { RouterProvider } from "../router";
import { AppShell, ChatComposer, ChatSidebar, EntityChips, RecipeCard } from "./ui";

const cooksyState = vi.hoisted(() => ({
  user: null,
  isFavorite: vi.fn(() => false),
  toggleFavorite: vi.fn(),
}));

vi.mock("../state", () => ({
  useCooksy: () => cooksyState,
}));

describe("shared UI components", () => {
  beforeEach(() => {
    cooksyState.user = null;
    cooksyState.isFavorite.mockReturnValue(false);
    cooksyState.toggleFavorite.mockReset();
    window.history.replaceState({}, "", "/");
  });

  it("submits a trimmed cooking request and clears the composer", () => {
    const onSubmit = vi.fn();
    render(<ChatComposer onSubmit={onSubmit}/>);

    const textbox = screen.getByRole("textbox");
    const button = screen.getByRole("button", { name: "Send message" });
    expect(button).toBeDisabled();

    fireEvent.change(textbox, { target: { value: "  chicken pasta  " } });
    fireEvent.click(button);

    expect(onSubmit).toHaveBeenCalledWith("chicken pasta");
    expect(textbox).toHaveValue("");
  });

  it("sends a home chat message with Enter", () => {
    const onSubmit = vi.fn();
    render(<ChatComposer onSubmit={onSubmit}/>);

    const textbox = screen.getByRole("textbox");
    fireEvent.change(textbox, { target: { value: "What can I cook tonight?" } });
    fireEvent.keyDown(textbox, { key: "Enter", code: "Enter" });

    expect(onSubmit).toHaveBeenCalledWith("What can I cook tonight?");
    expect(textbox).toHaveValue("");
  });

  it("keeps Shift+Enter available for a new line", () => {
    const onSubmit = vi.fn();
    render(<ChatComposer onSubmit={onSubmit}/>);

    const textbox = screen.getByRole("textbox");
    fireEvent.change(textbox, { target: { value: "First line" } });
    fireEvent.keyDown(textbox, { key: "Enter", code: "Enter", shiftKey: true });

    expect(onSubmit).not.toHaveBeenCalled();
    expect(textbox).toHaveValue("First line");
  });

  it("keeps the chat viewport pinned to its newest message", () => {
    const initialSearch = {
      messages: [{ id: "1", sender: "user", text: "Hello" }],
      loading: false,
      extraction: null,
    };
    const { container, rerender } = render(<ChatSidebar search={initialSearch} onSubmit={vi.fn()}/>);
    const history = container.querySelector(".chat-history");
    Object.defineProperty(history, "scrollHeight", { configurable: true, value: 480 });

    rerender(
      <ChatSidebar
        search={{ ...initialSearch, messages: [...initialSearch.messages, { id: "2", sender: "cooksy", text: "Hi there!" }] }}
        onSubmit={vi.fn()}
      />,
    );

    expect(history.scrollTop).toBe(480);
  });

  it("lets users remove individual cooking-request entities", () => {
    const onRemove = vi.fn();
    render(
      <EntityChips
        extraction={{ recipe_name: "pizza", ingredients: ["tomato"], max_ready_time: 30 }}
        onRemove={onRemove}
      />,
    );

    fireEvent.click(screen.getByRole("button", { name: "Remove pizza" }));

    expect(onRemove).toHaveBeenCalledWith("recipe_name", "pizza", "pizza");
    expect(screen.getByRole("button", { name: "Remove tomato" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Remove Under 30 min" })).toBeInTheDocument();
  });

  it("renders safe recipe fallbacks when optional provider data is absent", () => {
    render(
      <RouterProvider>
        <RecipeCard recipe={{ id: 42, title: "Simple Supper", image: null }}/>
      </RouterProvider>,
    );

    expect(screen.getByRole("img", { name: "Simple Supper" })).toHaveAttribute("src", "/imgs/noImageFound.png");
    expect(screen.getByText("Flexible")).toBeInTheDocument();
    expect(screen.getByText("Nutrition varies")).toBeInTheDocument();
    expect(screen.getByText("International")).toBeInTheDocument();
  });

  it("sends anonymous users to login before saving a favorite", () => {
    window.history.replaceState({}, "", "/recipes/42");
    render(
      <RouterProvider>
        <RecipeCard recipe={{ id: 42, title: "Simple Supper" }}/>
      </RouterProvider>,
    );

    fireEvent.click(screen.getByRole("button", { name: "Save to favorites" }));

    expect(window.location.pathname).toBe("/login");
    expect(new URLSearchParams(window.location.search).get("returnTo")).toBe("/recipes/42");
  });

  it("shows a signed-in Google user's avatar in navigation", () => {
    cooksyState.user = { name: "Alex", avatar: "https://example.com/alex.jpg" };
    render(<RouterProvider><AppShell><main>Home</main></AppShell></RouterProvider>);

    expect(screen.getByRole("img", { name: "Alex's profile" })).toHaveAttribute("src", "https://example.com/alex.jpg");
  });
});
