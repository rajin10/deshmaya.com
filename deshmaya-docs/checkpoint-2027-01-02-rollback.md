# Desh Maya Checkpoint — 2027-01-02

## Checkpoint ki
- Tag: `checkpoint-2027-01-02`
- Base commit: `cec381a` (V203 technical SEO) + ei doc commit
- Obostha: website buyer-ready content, Sustainability page, Terms page,
  GTM/GA4/Search Console integration (local), analytics events,
  server-side tracking preparation (default OFF), technical SEO —
  sob local commit, push pending Fahad approval.
- Test proof: full suite 1492 passed / 0 failed (V203 somoy);
  checkpoint somoy abar run kore verify kora hoyeche.

## Rollback kivabe (problem hole)
1. Age current obostha bachao: `git status` clean kina dekho,
   dorkar hole `git stash` ba alada branch e commit rakho.
2. Checkpoint e fire jete:
   - Sudhu dekhte/check korte: `git checkout checkpoint-2027-01-02`
   - Main ke checkpoint e firiye ante (Fahad approval lagbe):
     `git checkout main && git reset --hard checkpoint-2027-01-02`
3. Push kora hoy nai, tai live site e rollback lagbe na —
   live site ekhono ager version ei ache.
4. Push er por problem hole: checkpoint commit diye revert commit
   baniye push korte hobe (force-push na), Fahad approval shoho.

## Niyom
- Ei checkpoint er porer kaj alada commit e hobe, jeno jekono somoy
  ekhane fire asha jay.
- Tag delete/move kora jabe na Fahad na bolle.
