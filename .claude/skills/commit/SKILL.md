---
name: commit
description: Analyze git changes, group them logically, and create commits with clear English messages
disable-model-invocation: true
user-invocable: true
allowed-tools: Bash, Read, Grep, Glob, Agent
effort: high
---

# Smart Git Commit

Analyze all pending git changes and commit them with clear, direct English messages. Split into multiple commits when changes are logically independent.

The session can start in `plugin/`, the folder that holds both plugin repositories and is not a repository itself. So every git command of this skill runs on the repository that holds it, `${CLAUDE_SKILL_DIR}/../../..`: use `git -C <that path>` for `add` and `commit` too, with paths relative to it.

## Current git state

- Current branch: !`git -C "${CLAUDE_SKILL_DIR}/../../.." branch --show-current`
- Default branch: !`git -C "${CLAUDE_SKILL_DIR}/../../.." symbolic-ref --short refs/remotes/origin/HEAD 2>/dev/null || echo "UNKNOWN - run: git -C <repo> remote set-head origin --auto"`
- Status: !`git -C "${CLAUDE_SKILL_DIR}/../../.." status --short`
- Staged diff: !`git -C "${CLAUDE_SKILL_DIR}/../../.." diff --cached --stat`
- Unstaged diff: !`git -C "${CLAUDE_SKILL_DIR}/../../.." diff --stat`
- Untracked files: !`git -C "${CLAUDE_SKILL_DIR}/../../.." ls-files --others --exclude-standard`
- Recent commits (for style reference): !`git -C "${CLAUDE_SKILL_DIR}/../../.." log --oneline -10`

## Instructions

0. **Refuse to commit onto the default branch.** `main` only receives work through GitHub pull requests: a commit made there skips review and has to be untangled later. If the current branch is the default branch, do NOT commit. Instead:
   - Analyze the changes first (step 1) and group them (step 2), so you know what the work actually is.
   - Propose a branch name derived from the largest group, in kebab-case, and ask the user to confirm or rename it.
   - On confirmation run `git switch -c <name>` — it carries the uncommitted changes over and leaves the default branch untouched — then continue from step 3.
   - If the groups turn out to be unrelated pieces of work, say so and propose one branch per piece, handling them one at a time.

1. **Analyze all changes** (staged, unstaged, untracked). Read the actual diffs and changed files to understand what each change does.

2. **Group changes logically**. Each group should represent one coherent unit of work. Examples of good groupings:
   - A new feature (gateway + controller + template changes)
   - A refactoring (rename, move, restructure)
   - A bug fix
   - Configuration, build or CI changes
   - Test additions/modifications
   - A release (version bump in every place that declares it, plus the changelog section)
   Do NOT over-split: if all changes are part of the same feature/task, use a single commit.

   Grouping is per change, not per file: an unrelated change often hides inside a file that otherwise belongs to one group — a dependency bump in `composer.json` next to a new script, a stray entry in a changelog. When that happens, revert that specific edit, commit the coherent group, then re-apply it and commit it on its own.

3. **For each group, create a commit**:
   - Stage only the files belonging to that group using `git add <specific files>`
   - Write a commit message that is:
     - In English
     - Direct and concise (1 line summary, optional body if needed)
     - Descriptive of WHAT changed and WHY (not HOW)
     - Using imperative mood ("Add", "Fix", "Refactor", "Remove", "Update")
   - Do NOT add any Co-Authored-By or AI references
   - Do NOT write `#<number>`, `Fixes #<number>` or `Closes #<number>`: on GitHub they link or close issues and pull requests, and the pull request is the place for that.
   - Use a HEREDOC for the message:
     ```
     git commit -m "$(cat <<'EOF'
     Summary line here

     Optional body explaining why.
     EOF
     )"
     ```

4. **Commit order**: If commits have dependencies, commit the foundational changes first (e.g., new models before the service that uses them).

5. **Deleted files**: Use `git add <file>` to stage deletions too. If a file was deleted and replaced by a new one, group them in the same commit.

6. **After all commits**, run `git log --oneline -5` to show the user what was committed.

## Rules

- NEVER use `git add -A` or `git add .` — always add specific files
- NEVER amend existing commits
- NEVER commit onto the default branch — see step 0
- NEVER push to remote
- If there are no changes to commit, inform the user
- If unsure about grouping, prefer fewer commits over many tiny ones
