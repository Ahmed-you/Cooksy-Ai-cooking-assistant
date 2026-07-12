import { useState } from "react";
import React from "react";
import ReactDOM from "react-dom/client";
import App from "./App.jsx";
import "./styles/cooksy.css";

ReactDOM.createRoot(document.getElementById("root")).render(
  <React.StrictMode>
    <App />
  </React.StrictMode>
);
function ChatInput({ onSend, disabled }) {
  const [value, setValue] = useState("");

  function handleSubmit(event) {
    event.preventDefault();

    const message = value.trim();

    if (!message || disabled) return;

    onSend(message);
    setValue("");
  }

  return (
    <form className="form-container" onSubmit={handleSubmit}>
      <div className="input-container">
        <input
          className="cooksy-inp"
          type="text"
          placeholder="What’s in your kitchen? Let me help you cook."
          autoComplete="off"
          spellCheck="false"
          value={value}
          onChange={(event) => setValue(event.target.value)}
          disabled={disabled}
        />

        {value.trim().length === 0 ? (
          <img src="/imgs/search-icon.svg" className="search-icon" alt="search" />
        ) : (
          <button className="send-button" type="submit" disabled={disabled}>
            <img src="/imgs/send-icon.svg" className="send-icon" alt="send" />
          </button>
        )}
      </div>
    </form>
  );
}

export default ChatInput;