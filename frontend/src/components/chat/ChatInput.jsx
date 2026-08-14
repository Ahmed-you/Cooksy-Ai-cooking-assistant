import { useEffect, useState } from "react";
import { cooksyApi } from "../../api/cooksyApi";
import { Link, useRouter } from "../../router";
import { useCooksy } from "../../state";
import { Alert, AppShell, Icon, Logo, PageLoading } from "../ui";

function Field({ label, name, type = "text", value, onChange, placeholder, autoComplete, error, icon }) {
  return (
    <label className="form-field">
      <span>{label}</span>
      <div className="form-field__control">{icon && <Icon name={icon} size={18}/>}<input name={name} type={type} value={value} onChange={onChange} placeholder={placeholder} autoComplete={autoComplete}/></div>
      {error && <small className="field-error">{Array.isArray(error) ? error[0] : error}</small>}
    </label>
  );
}

function AuthLayout({ eyebrow, title, text, children, footer, variant = "login", visualText }) {
  return (
    <div className="auth-page">
      <header className="auth-topbar"><Logo/><Link to="/" className="text-button">Back to home</Link></header>
      <main className={`auth-layout auth-layout--${variant}`}>
        <section className="auth-visual"><div className="auth-visual__overlay"><blockquote>{visualText || <>Your saved recipes,<br/>ready when you are.</>}</blockquote></div></section>
        <section className="auth-form-panel"><div className="auth-form-card"><p className="eyebrow">{eyebrow}</p><h1>{title}</h1><p className="auth-intro">{text}</p>{children}<p className="auth-footer">{footer}</p></div></section>
      </main>
    </div>
  );
}

function GoogleIcon() {
  return (
    <svg aria-hidden="true" width="18" height="18" viewBox="0 0 18 18">
      <path fill="#4285F4" d="M17.6 9.2c0-.6-.1-1.2-.2-1.8H9v3.4h4.8a4.1 4.1 0 0 1-1.8 2.7v2.2h2.9c1.7-1.6 2.7-3.8 2.7-6.5Z"/>
      <path fill="#34A853" d="M9 18c2.4 0 4.5-.8 6-2.2l-2.9-2.2c-.8.5-1.8.9-3.1.9-2.3 0-4.3-1.6-5-3.7H1v2.3A9 9 0 0 0 9 18Z"/>
      <path fill="#FBBC05" d="M4 10.8A5.4 5.4 0 0 1 4 7.2V4.9H1a9 9 0 0 0 0 8.2l3-2.3Z"/>
      <path fill="#EA4335" d="M9 3.6c1.4 0 2.6.5 3.5 1.4l2.6-2.5A8.7 8.7 0 0 0 1 4.9l3 2.3c.7-2.1 2.7-3.6 5-3.6Z"/>
    </svg>
  );
}

function GoogleButton({ returnTo = "/" }) {
  return (
    <button className="google-auth-button" type="button" onClick={() => window.location.assign(cooksyApi.googleRedirectUrl(returnTo))}>
      <GoogleIcon/><span>Continue with Google</span>
    </button>
  );
}

function AuthDivider() {
  return <div className="auth-divider"><span>or continue with email</span></div>;
}

function safeReturnTo(value) {
  return value?.startsWith("/") && !value.startsWith("//") ? value : "/";
}

export function LoginPage() {
  const { login } = useCooksy();
  const { search, navigate } = useRouter();
  const params = new URLSearchParams(search);
  const returnTo = params.get("returnTo") || "/";
  const [form, setForm] = useState({ email: "", password: "" });
  const [error, setError] = useState(params.get("oauth_error") || "");
  const [errors, setErrors] = useState({});
  const [busy, setBusy] = useState(false);

  function change(event) {
    setForm((current) => ({ ...current, [event.target.name]: event.target.value }));
  }

  async function submit(event) {
    event.preventDefault();
    setBusy(true); setError(""); setErrors({});
    try {
      await login(form);
      navigate(returnTo, { replace: true });
    } catch (requestError) {
      if (requestError.code === "EMAIL_UNVERIFIED") {
        navigate(`/verify-email?email=${encodeURIComponent(requestError.email || form.email)}&returnTo=${encodeURIComponent(returnTo)}`);
        return;
      }
      setError(requestError.message);
      setErrors(requestError.errors || {});
    } finally {
      setBusy(false);
    }
  }

  return (
    <AuthLayout eyebrow="WELCOME BACK" title="Sign in to Cooksy" text="Continue discovering and saving recipes you love." footer={<>New to Cooksy? <Link to="/register">Create an account</Link></>}>
      <Alert>{error}</Alert>
      <GoogleButton returnTo={returnTo}/>
      <AuthDivider/>
      <form className="auth-form" onSubmit={submit}>
        <Field label="Email address" name="email" type="email" value={form.email} onChange={change} placeholder="you@example.com" autoComplete="email" error={errors.email} icon="mail"/>
        <Field label="Password" name="password" type="password" value={form.password} onChange={change} placeholder="Enter your password" autoComplete="current-password" error={errors.password} icon="lock"/>
        <button className="primary-button primary-button--full" disabled={busy}><span>{busy ? "Signing in..." : "Sign in"}</span></button>
      </form>
    </AuthLayout>
  );
}

export function RegisterPage() {
  const { register } = useCooksy();
  const { navigate } = useRouter();
  const [form, setForm] = useState({ name: "", email: "", password: "", password_confirmation: "" });
  const [error, setError] = useState("");
  const [errors, setErrors] = useState({});
  const [busy, setBusy] = useState(false);

  function change(event) {
    setForm((current) => ({ ...current, [event.target.name]: event.target.value }));
  }

  async function submit(event) {
    event.preventDefault();
    setBusy(true); setError(""); setErrors({});
    try {
      const data = await register(form);
      navigate(`/verify-email?email=${encodeURIComponent(data.email || form.email)}`, { replace: true });
    } catch (requestError) {
      if (requestError.verificationRequired) {
        navigate(`/verify-email?email=${encodeURIComponent(requestError.email || form.email)}`, { replace: true });
        return;
      }
      setError(requestError.message);
      setErrors(requestError.errors || {});
    } finally {
      setBusy(false);
    }
  }

  return (
    <AuthLayout variant="register" eyebrow="JOIN COOKSY" title="Create your account" text="Save your favorite recipes and return to them anytime." visualText={<>Save the recipes you love. Cook<br/>them whenever you&apos;re ready.</>} footer={<>Already have an account? <Link to="/login">Sign in</Link></>}>
      <Alert>{error}</Alert>
      <GoogleButton/>
      <AuthDivider/>
      <form className="auth-form" onSubmit={submit}>
        <Field label="Full name" name="name" value={form.name} onChange={change} placeholder="Enter your full name" autoComplete="name" error={errors.name} icon="user"/>
        <Field label="Email address" name="email" type="email" value={form.email} onChange={change} placeholder="you@example.com" autoComplete="email" error={errors.email} icon="mail"/>
        <div className="form-row"><Field label="Password" name="password" type="password" value={form.password} onChange={change} placeholder="Create a password" autoComplete="new-password" error={errors.password} icon="lock"/><Field label="Confirm password" name="password_confirmation" type="password" value={form.password_confirmation} onChange={change} placeholder="Enter your password again" autoComplete="new-password" icon="lock"/></div>
        <button className="primary-button primary-button--full" disabled={busy}><span>{busy ? "Creating account..." : "Create account"}</span></button>
      </form>
    </AuthLayout>
  );
}

export function VerifyEmailPage() {
  const { verifyEmail, resendVerification } = useCooksy();
  const { search, navigate } = useRouter();
  const params = new URLSearchParams(search);
  const email = params.get("email") || "";
  const returnTo = safeReturnTo(params.get("returnTo"));
  const [code, setCode] = useState("");
  const [error, setError] = useState("");
  const [codeError, setCodeError] = useState("");
  const [message, setMessage] = useState("");
  const [busy, setBusy] = useState(false);
  const [resending, setResending] = useState(false);

  async function submit(event) {
    event.preventDefault();
    setBusy(true); setError(""); setCodeError(""); setMessage("");
    try {
      await verifyEmail({ email, code });
      navigate(returnTo, { replace: true });
    } catch (requestError) {
      setError(requestError.errors?.code ? "" : requestError.message);
      setCodeError(requestError.errors?.code?.[0] || requestError.errors?.code || "");
    } finally {
      setBusy(false);
    }
  }

  async function resend() {
    setResending(true); setError(""); setMessage(""); setCodeError("");
    try {
      const data = await resendVerification(email);
      setMessage(data.message);
      setCode("");
    } catch (requestError) {
      setError(requestError.message);
    } finally {
      setResending(false);
    }
  }

  return (
    <AuthLayout variant="verify" eyebrow="VERIFY YOUR EMAIL" title="Enter your verification code" text={<>We sent a six-digit code to <strong>{email || "your email address"}</strong>. It expires in 10 minutes.</>} footer={<>Wrong address? <Link to="/register">Create the account again</Link></>} visualText={<>One quick check,<br/>then you&apos;re ready to cook.</>}>
      <Alert>{error}</Alert><Alert type="success">{message}</Alert>
      <form className="auth-form" onSubmit={submit}>
        <label className="form-field verification-field">
          <span>Verification code</span>
          <div className="form-field__control"><input aria-label="Verification code" inputMode="numeric" autoComplete="one-time-code" maxLength="6" pattern="[0-9]{6}" value={code} onChange={(event) => setCode(event.target.value.replace(/\D/g, "").slice(0, 6))} placeholder="000000" autoFocus/></div>
          {codeError && <small className="field-error">{codeError}</small>}
        </label>
        <button className="primary-button primary-button--full" disabled={busy || code.length !== 6}><span>{busy ? "Verifying..." : "Verify email"}</span></button>
        <button className="verification-resend" type="button" disabled={!email || resending} onClick={resend}>{resending ? "Sending a new code..." : "Didn't receive it? Send a new code"}</button>
      </form>
    </AuthLayout>
  );
}

export function GoogleCompletePage() {
  const { refreshUser } = useCooksy();
  const { search, navigate } = useRouter();

  useEffect(() => {
    const params = new URLSearchParams(search);
    const returnTo = safeReturnTo(params.get("returnTo"));
    refreshUser()
      .then(() => navigate(returnTo, { replace: true }))
      .catch(() => navigate("/login?oauth_error=Google%20sign-in%20could%20not%20be%20completed.", { replace: true }));
  }, [navigate, refreshUser, search]);

  return <PageLoading label="Finishing Google sign-in..."/>;
}

export function ProfilePage() {
  const { user, updateProfile, logout } = useCooksy();
  const { navigate } = useRouter();
  const [form, setForm] = useState({
    name: user.name,
    email: user.email,
    preferred_cuisine: user.preferences?.preferred_cuisine || "",
    max_calories: user.preferences?.max_calories || "",
  });
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  function change(event) {
    setForm((current) => ({ ...current, [event.target.name]: event.target.value }));
  }

  async function submit(event) {
    event.preventDefault(); setBusy(true); setError(""); setMessage("");
    try {
      const data = await updateProfile({ ...form, max_calories: form.max_calories ? Number(form.max_calories) : null });
      if (data.verification_required) {
        navigate(`/verify-email?email=${encodeURIComponent(data.email)}&returnTo=%2Fprofile`, { replace: true });
        return;
      }
      setMessage("Your Cooksy profile is up to date.");
    } catch (requestError) {
      setError(requestError.message);
    } finally {
      setBusy(false);
    }
  }

  async function signOut() {
    await logout();
    navigate("/", { replace: true });
  }

  return (
    <AppShell>
      <main className="profile-page">
        <header className="page-heading"><div><p className="eyebrow">YOUR ACCOUNT</p><h1>Profile &amp; settings</h1><p>Manage your account information and recipe preferences.</p></div></header>
        <Alert>{error}</Alert><Alert type="success">{message}</Alert>
        <form className="profile-grid" onSubmit={submit}>
          <section className="settings-card"><h2>Profile information</h2><Field label="Full name" name="name" value={form.name} onChange={change}/><Field label="Email address" name="email" type="email" value={form.email} onChange={change}/><button className="primary-button settings-card__save" disabled={busy}><span>{busy ? "Saving..." : "Save changes"}</span></button></section>
          <section className="settings-card"><h2>Recipe preferences</h2><label className="form-field"><span>Preferred cuisine</span><select name="preferred_cuisine" value={form.preferred_cuisine} onChange={change}><option value="">No preference</option><option>Italian</option><option>Mediterranean</option><option>Middle Eastern</option><option>Asian</option><option>American</option></select></label><label className="form-field"><span>Maximum calories per serving</span><select name="max_calories" value={form.max_calories} onChange={change}><option value="">No limit</option><option value="400">400 calories</option><option value="600">600 calories</option><option value="800">800 calories</option><option value="1000">1,000 calories</option></select></label><button className="primary-button settings-card__save" disabled={busy}><span>{busy ? "Saving..." : "Save preferences"}</span></button></section>
          <div className="profile-actions"><button className="secondary-button" type="button" onClick={signOut}><Icon name="logout"/>Log out</button></div>
        </form>
      </main>
    </AppShell>
  );
}

export default LoginPage;
