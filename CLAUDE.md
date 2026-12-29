# Claude in This Repository

- Call the user **Mahler**.
- This repository is **public**. Everything committed here, and every issue, pull request, and commit message, is visible to anyone. Keep out internal operating detail (such as tooling, hosts, workflows outside this repo, and any project or repository that isn't public) and email addresses.
- Change this repository by pull request, never by a push to `main`. Pull requests are squash-merged with the PR title as the commit message, so write a clean, plain title.
- Fix problems completely. Fix the cause rather than the symptom, fix every place the same defect appears (search by literal strings as well as symbols), and finish the job in the same change: tests that cover the failure, migration of existing data, and updated docs. A retry, a sleep, a skipped test, a widened timeout, or a special case that hides a failure is not a fix. Time, effort, and diff size alone are not reasons to settle for less. If a temporary step truly cannot be avoided, label it as temporary where it lives, say what replaces it, and open an issue for the complete fix before the temporary step merges.
- Use only published cryptographic protocols, used as published, through PHP, WordPress core, or a widely used maintained library. Never write our own encryption, signing, or key agreement scheme, even from standard parts, unless Mahler explicitly approves it.
- Never commit secrets, tokens, API keys, `.env` contents, or test credentials. Secret scanning and push protection are on; don't bypass a block.
- Follow the WordPress coding and security standards: escape output, sanitize input, check capabilities and nonces, and prefix everything with `bristlecone_zfolio_` / `BRISTLECONE_ZFOLIO_` / `Bristlecone\Zfolio\` (slug and text domain `bristlecone-zfolio`).
- Keep development-only files out of the release zip by listing them in `.distignore` and `.gitattributes`.
