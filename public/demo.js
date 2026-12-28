const $ = (id) => document.getElementById(id);
const PAGE = 7;
const LINES = {
  Ines: ["Bread is out of the oven.", "Found my keys. They were in the door.", "First frost on the window this morning.", "The library is open late on Thursdays.", "New shoes, old puddles."],
  Nova: ["New single on Friday.", "Thank you, Lisbon!", "Rehearsal ran until three in the morning.", "Tour dates are up.", "We found the missing guitar."],
};

let reader = 0;
let before = null; // the cursor; null is the top of the feed
let next = null;
let line = Math.floor(Math.random() * 5);
let shown = 0; // the number of the last request for the feed, so that a slow answer cannot replace a newer one
let lastDelivery = "";

async function call(path, options) {
  const response = await fetch(path, options);
  if (response.status === 204) return null;
  const body = await response.json();
  if (!response.ok) throw new Error(body.detail ?? body.title);
  return body;
}

function element(tag, text, className = "") {
  const node = document.createElement(tag);
  node.textContent = text;
  node.className = className;
  return node;
}

function guarded(action) {
  return async (...args) => {
    try {
      await action(...args);
    } catch (error) {
      $("status").textContent = error.message;
      $("status").classList.add("bad");
    }
  };
}

const number = (n) => n.toLocaleString("en-US");

function showPeople(state) {
  if (!$("readers").querySelector("input")) {
    for (const { id, name } of state.readers) {
      const label = element("label", "");
      const input = Object.assign(document.createElement("input"), { type: "radio", name: "reader", value: id, checked: id === reader });
      input.addEventListener("change", guarded(() => choose(id)));
      label.append(input, element("span", name));
      $("readers").append(label);
    }
    for (const author of state.authors) {
      const button = element("button", `Post as ${author.name}`);
      button.type = "button";
      button.append(element("small", `${number(author.followers)} followers, ${author.celebrity ? "celebrity" : "ordinary"}`));
      button.addEventListener("click", guarded(() => post(author)));
      $("authors").append(button);
    }
  }
  $("follows").replaceChildren(...state.authors.map((author) => {
    const label = element("label", "");
    const input = Object.assign(document.createElement("input"), { type: "checkbox", checked: author.followed });
    input.addEventListener("change", guarded(async () => {
      await call(`/api/users/${reader}/following/${author.id}`, { method: input.checked ? "PUT" : "DELETE" });
      before = null;
      await showFeed();
      await refresh();
      await compare();
    }));
    label.append(input, ` Follows ${author.name}`);
    return label;
  }));
  $("push-rows").textContent = number(state.authors.find((author) => !author.celebrity)?.followers ?? 0);
}

function showFanOut(state) {
  const { post, batch } = state;
  if (!post) return;
  const merged = post.delivery === "merged";
  const batches = merged ? 0 : Math.ceil(post.followers / batch);
  const done = merged ? 0 : Math.ceil(post.reached / batch);
  const killed = post.killed_batch;
  const dead = killed !== null && post.delivery === "pushing" && done <= killed;
  $("what").textContent = merged
    ? `${post.author}'s post was not pushed to anybody. ${number(post.followers)} followers find it when they read.`
    : `Feeds that have ${post.author}'s post stored. The others merge it in until they do.`;
  $("reached").textContent = number(merged ? 0 : post.reached);
  $("total").textContent = `of ${number(post.followers)}`;
  $("cells").replaceChildren(...Array.from({ length: batches }, (_, i) => element("i", "", i < done ? "done" : dead && i === killed ? "killed" : "")));
  $("kill").disabled = post.delivery !== "pushing" || state.killing || dead;
  $("status").classList.toggle("bad", dead);
  $("status").textContent = merged
    ? "Done with one row. No follower's feed was written."
    : dead ? `Killed in batch ${killed + 1}. Its ${number(batch)} rows are rolled back, and a new worker is starting.`
      : post.delivery === "pushing" ? `Batch ${done + 1} of ${batches}${killed !== null ? ". A new worker went on where the last commit was" : ""}${post.jobs > 1 ? `. ${post.jobs - 1} more in the queue` : ""}`
        : `Stored for everybody${killed !== null ? `, once each, although a worker was killed in batch ${killed + 1}` : ""}.`;
}

async function showFeed() {
  const request = ++shown;
  const page = await call(`/api/users/${reader}/feed?limit=${PAGE}${before ? `&before=${before}` : ""}`);
  if (request !== shown) return;
  next = page.next;
  $("posts").replaceChildren(...page.items.map((item) => {
    const row = document.createElement("li");
    const text = document.createElement("p");
    text.append(element("strong", item.author), " ", element("span", `#${item.id}`), document.createElement("br"), item.body);
    row.append(text, element("b", { stored: "stored", merged: "merged in", older: "from query" }[item.source], item.source));
    return row;
  }));
  $("older").disabled = next === null;
  $("newest").disabled = before === null;
}

async function compare() {
  const current = reader;
  const result = await call(`/demo/compare/${reader}`);
  if (current !== reader) return;
  const name = $("readers").querySelector("input:checked").nextSibling.textContent;
  $("read-label").textContent = `First 20 posts for ${name}, who follows ${result.authors} authors`;
  $("read-stored").textContent = `${result.stored_ms} ms`;
  $("read-plain").textContent = `${result.plain_ms} ms`;
  $("about").textContent = `Reading: Feedline with its stored feed on the left, and a query that merges everything on the right. Median of 15 reads, measured just now on this machine. ${result.same
    ? "Both ways gave the same posts in the same order."
    : "THE TWO WAYS GAVE DIFFERENT POSTS. This is a bug."}`;
}

async function refresh() {
  const state = await call(`/demo/state/${reader}`);
  showPeople(state);
  showFanOut(state);
  const delivery = state.post ? `${state.post.id} ${state.post.delivery}` : "";
  if (delivery !== lastDelivery) {
    lastDelivery = delivery;
    if (before === null) await showFeed();
  }
  return state;
}

async function choose(id) {
  reader = id;
  before = null;
  await Promise.all([refresh(), showFeed()]);
  await compare();
}

async function post(author) {
  const lines = LINES[author.name];
  await call("/api/posts", {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ author_id: author.id, body: lines[line++ % lines.length] }),
  });
  before = null;
  await refresh();
  await showFeed();
}

async function watch() {
  let wait = 1500;
  try {
    if ((await refresh()).post?.delivery === "pushing") wait = 250;
  } catch (error) {
    $("status").textContent = error.message;
  }
  setTimeout(watch, wait);
}

$("kill").addEventListener("click", guarded(async () => {
  $("kill").disabled = true;
  await call("/demo/kill", { method: "POST" });
}));
$("older").addEventListener("click", guarded(async () => {
  before = next;
  await showFeed();
}));
$("newest").addEventListener("click", guarded(async () => {
  before = null;
  await showFeed();
}));

guarded(async () => {
  const state = await call("/demo/state/0");
  await choose(state.readers[0].id);
  await watch();
})();
