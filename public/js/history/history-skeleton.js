async function loadHistory() {
  const skeleton = document.getElementById('historySkeleton');
  const list = document.getElementById('historyList');

  try {
    const res = await fetch('/api/history');
    const checks = await res.json();

    renderHistoryCards(checks); // builds cards into #historyList, each with class "history-card"

    // ease the skeleton out, then swap visibility so the card
    // cascade-in animation (defined in animations.css) plays cleanly
    skeleton.classList.add('is-leaving');
    setTimeout(() => {
      skeleton.classList.add('hidden');
      skeleton.classList.remove('is-leaving');
      list.classList.remove('hidden');
    }, 200); // matches --dur-fast in animations.css

  } catch (err) {
    // fall back to hiding the skeleton and showing an error/empty state
    skeleton.classList.add('hidden');
    list.classList.remove('hidden');
    console.error('Failed to load history', err);
  }
}

function renderHistoryCards(checks) {
  const list = document.getElementById('historyList');
  list.innerHTML = checks.map(check => `
    <div class="history-card bg-white border border-gray-200 rounded-2xl p-5 flex items-center gap-4" data-id="${check.id}">
      <!-- card contents (icon, filename, match %, actions) -->
    </div>
  `).join('');
}

/* Example: removing a card after a confirmed delete, using the
   .is-removing class so it eases out instead of vanishing instantly */
function removeHistoryCard(id) {
  const card = document.querySelector(`.history-card[data-id="${id}"]`);
  if (!card) return;
  card.classList.add('is-removing');
  card.addEventListener('animationend', () => card.remove(), { once: true });
}