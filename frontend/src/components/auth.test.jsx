import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { LoginPage, RegisterPage, VerifyEmailPage } from "./chat/ChatInput";
import { RouterProvider } from "../router";
import { cooksyApi } from "../api/cooksyApi";

const authState = vi.hoisted(() => ({
  login: vi.fn(),
  register: vi.fn(),
  verifyEmail: vi.fn(),
  resendVerification: vi.fn(),
}));

vi.mock("../state", () => ({
  useCooksy: () => authState,
}));

describe("authentication screens", () => {
  beforeEach(() => {
    Object.values(authState).forEach((mock) => mock.mockReset());
    window.history.replaceState({}, "", "/");
  });

  it("starts local Google OAuth on the callback's 127.0.0.1 host", () => {
    expect(cooksyApi.googleRedirectUrl("/profile")).toBe(
      "http://127.0.0.1:8000/auth/google/redirect?returnTo=%2Fprofile",
    );
  });

  it("sends new accounts to email verification", async () => {
    authState.register.mockResolvedValue({ email: "cook@example.com", verification_required: true });
    window.history.replaceState({}, "", "/register");
    render(<RouterProvider><RegisterPage/></RouterProvider>);

    fireEvent.change(screen.getByLabelText("Full name"), { target: { value: "Cook Tester" } });
    fireEvent.change(screen.getByLabelText("Email address"), { target: { value: "cook@example.com" } });
    fireEvent.change(screen.getByLabelText("Password", { selector: "input" }), { target: { value: "cooksy123" } });
    fireEvent.change(screen.getByLabelText("Confirm password"), { target: { value: "cooksy123" } });
    fireEvent.click(screen.getByRole("button", { name: "Create account" }));

    await waitFor(() => expect(window.location.pathname).toBe("/verify-email"));
    expect(new URLSearchParams(window.location.search).get("email")).toBe("cook@example.com");
  });

  it("redirects a valid-password unverified login to the code screen", async () => {
    authState.login.mockRejectedValue(Object.assign(new Error("Verify your email address before signing in."), {
      code: "EMAIL_UNVERIFIED",
      email: "cook@example.com",
      errors: {},
    }));
    window.history.replaceState({}, "", "/login?returnTo=%2Ffavorites");
    render(<RouterProvider><LoginPage/></RouterProvider>);

    fireEvent.change(screen.getByLabelText("Email address"), { target: { value: "cook@example.com" } });
    fireEvent.change(screen.getByLabelText("Password"), { target: { value: "cooksy123" } });
    fireEvent.click(screen.getByRole("button", { name: "Sign in" }));

    await waitFor(() => expect(window.location.pathname).toBe("/verify-email"));
    const params = new URLSearchParams(window.location.search);
    expect(params.get("email")).toBe("cook@example.com");
    expect(params.get("returnTo")).toBe("/favorites");
  });

  it("verifies a six-digit code and completes sign-in", async () => {
    authState.verifyEmail.mockResolvedValue({ id: 1, email: "cook@example.com", email_verified: true });
    window.history.replaceState({}, "", "/verify-email?email=cook%40example.com&returnTo=%2Fprofile");
    render(<RouterProvider><VerifyEmailPage/></RouterProvider>);

    fireEvent.change(screen.getByRole("textbox", { name: "Verification code" }), { target: { value: "123456" } });
    fireEvent.click(screen.getByRole("button", { name: "Verify email" }));

    await waitFor(() => expect(authState.verifyEmail).toHaveBeenCalledWith({ email: "cook@example.com", code: "123456" }));
    expect(window.location.pathname).toBe("/profile");
  });
});
