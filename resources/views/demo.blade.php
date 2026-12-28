<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Feedline - push, merge, and kill a worker</title>
  <link rel="icon" href="data:,">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Instrument+Serif&family=Inter+Tight:wght@400;500;600&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="/demo.css">
</head>
<body>
  <header class="top">
    <div>
      <h1>Feedline</h1>
      <p class="tagline">Ordinary posts are pushed to every follower. Celebrity posts are merged in when somebody reads. Every follower sees each post once, even if a worker dies halfway.</p>
    </div>
    <nav><a href="/docs/api">API docs</a></nav>
  </header>

  <main>
    <section class="panel" aria-label="Fan-out">
      <div class="actions" id="authors"></div>
      <p class="label" id="what">Post something, and watch how it reaches the followers.</p>
      <p class="amount"><span id="reached">-</span> <small id="total"></small></p>
      <div class="cells" id="cells" role="img" aria-label="One cell for each batch of followers"></div>
      <p class="keys">
        <span style="--key: var(--teal)">Batch stored</span>
        <span style="--key: var(--coral)">Worker killed here, batch rolled back</span>
      </p>
      <p class="status" id="status" role="status"></p>
      <button type="button" class="kill" id="kill" disabled>Kill the worker</button>
    </section>

    <section class="feed" aria-label="Home feed">
      <div class="feed-top">
        <fieldset class="modes" id="readers"><legend>Whose feed</legend></fieldset>
        <div class="follows" id="follows"></div>
      </div>
      <ol id="posts"></ol>
      <div class="pages">
        <button type="button" class="quiet" id="newest">Newest</button>
        <button type="button" class="quiet" id="older">Older posts</button>
      </div>
    </section>
  </main>

  <section class="costs" aria-label="Costs">
    <table>
      <thead><tr><th>What it costs</th><th>Pushed</th><th>Merged at read</th></tr></thead>
      <tbody>
        <tr><td>Feed rows written for one post</td><td id="push-rows">-</td><td id="merge-rows">0</td></tr>
        <tr><td id="read-label">First 20 posts</td><td id="read-stored">-</td><td id="read-plain">-</td></tr>
      </tbody>
    </table>
    <p class="about" id="about"></p>
  </section>

  <footer>
    <span>The worker is slowed down here, so that you can watch it. It is a real process, and it is really killed.</span>
    <span>Hamza Shafqat &middot; <a href="https://hamza-shafqat.pages.dev">hamza-shafqat.pages.dev</a></span>
  </footer>

  <script src="/demo.js"></script>
</body>
</html>
