## Summary
Describe what changed and why.

## Branch & Workflow Checklist
- [ ] Feature / fix branch was created from `develop` and targets `develop` (or is a `release` PR targeting `main` / back-merging into `develop`).
- [ ] Direct commits to `main` or `release` are avoided; changes go through Pull Requests.

## Testing & Packaging
- [ ] Ran `python code/dev-cluster/tests/validate_code.py`.
- [ ] Verified changes on the test cluster (`test_scenarios.py` / `test_mesh_federation.py`) if applicable.
- [ ] Rebuilt the release package with `python code/build_package.py` and bumped `code/mesh_federation/appinfo/info.xml` / updated `docs/` if needed.
