import { useState } from "react";
import ChatInput from "../components/chat/ChatInput";
import { findRecipes } from "../api/cooksyApi";
import RecipeGrid from "../components/recipes/RecipeGrid";
import RecipeDetailsModal from "../components/recipe-details/RecipeDetailsModal";
import CookingInstructionsModal from "../components/cooking/CookingInstructionsModal";
function ChatPage() {
  const [messages, setMessages] = useState([]);
  const [recipes, setRecipes] = useState([]);
  const [isLoading, setIsLoading] = useState(false);
  const [chatStarted, setChatStarted] = useState(false);
  const [selectedRecipe, setSelectedRecipe] = useState(null);
  const [cookingRecipe, setCookingRecipe] = useState(null);

  async function handleSend(userMessage) {
    setChatStarted(true);
    setIsLoading(true);
    setRecipes([]);

    const userBubble = {
      id: Date.now(),
      sender: "user",
      text: userMessage,
    };

    const loadingBubble = {
      id: "loading",
      sender: "cooksy",
      text: ". . .",
    };

    setMessages((oldMessages) => [...oldMessages, userBubble, loadingBubble]);

    try {
      const data = await findRecipes(userMessage);

      console.log("Laravel response:", data);

      const cooksyMessage =
        data?.AIData?.msg ||
        data?.msg ||
        data?.message ||
        "I received your request 🍳";

      const foundRecipes = data?.results || data?.recipes || [];

      setMessages((oldMessages) =>
        oldMessages
          .filter((message) => message.id !== "loading")
          .concat({
            id: Date.now() + 1,
            sender: "cooksy",
            text: cooksyMessage,
          }),
      );

      setRecipes(foundRecipes);
    } catch (error) {
      console.error(error);

      setMessages((oldMessages) =>
        oldMessages
          .filter((message) => message.id !== "loading")
          .concat({
            id: Date.now() + 1,
            sender: "cooksy",
            text: "Something went wrong while searching recipes.",
          }),
      );
    } finally {
      setIsLoading(false);
    }
  }

  return (
    <main
      className={`main-container ${chatStarted ? "ChatBoxFlexChange" : ""}`}
    >
      <div className="hader">
        <div className="logo-container">
          <h1 className="cooksy-txt">Cooksy</h1>
          <img src="/imgs/cooksy.png" className="cooksy-img" alt="Cooksy" />
        </div>

        {!chatStarted && (
          <h3 className="top-line">
            From ingredients to inspiration — Cooksy’s got you
          </h3>
        )}
      </div>

      {chatStarted && (
        <div className="chatBox">
          {messages.map((message) => (
            <div
              key={message.id}
              className={`msg-row ${
                message.sender === "user" ? "user" : "cooksy"
              }`}
            >
              {message.sender === "cooksy" && (
                <img
                  src="/imgs/cooksy.png"
                  className="cooksy-chat-icon"
                  alt="Cooksy"
                />
              )}

              <div
                className={
                  message.sender === "user" ? "user-bubble" : "cooksy-bubble"
                }
              >
                {message.text}
              </div>
            </div>
          ))}

          <RecipeGrid recipes={recipes} onSelectRecipe={setSelectedRecipe} />
        </div>
      )}

      {!chatStarted && (
        <h1 className="input-label">What can I Help you cook today?</h1>
      )}

      <ChatInput onSend={handleSend} disabled={isLoading} />

      {selectedRecipe && (
        <RecipeDetailsModal
          recipe={selectedRecipe}
          onClose={() => setSelectedRecipe(null)}
          onStartCooking={setCookingRecipe}
        />
      )}

      {cookingRecipe && (
        <CookingInstructionsModal
          recipe={cookingRecipe}
          onClose={() => setCookingRecipe(null)}
        />
      )}
    </main>
  );
}

export default ChatPage;
