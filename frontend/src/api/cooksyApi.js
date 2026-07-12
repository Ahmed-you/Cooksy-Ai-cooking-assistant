const API_BASE_URL = "http://127.0.0.1:8000/api";

export async function findRecipes(textInput) {
  const response = await fetch(
    `${API_BASE_URL}/find-recipes?textInput=${encodeURIComponent(textInput)}`
  );

  if (!response.ok) {
    throw new Error("Failed to find recipes");
  }

  return response.json();
}