<!-- Changelog of the next release, as Unraid users read it under Plugins: one "- ..." item per user-visible change, English, lines up to 100 characters. -->
<!-- The Release workflow puts these lines as ###<version> into costrel.plg, uses them as the release notes and empties this file (these comment lines stay). -->
- First release: cold backup of Unraid array shares to plain XFS disks in a USB dock, and a guided
  restore when a data disk of an array without parity fails.
- Plug in a cold disk: it backs up what changed for it, goes to sleep and is detached. A watcher
  keeps track of what is pending for each disk without waking a disk.
- Sources & Assignment: each share is cut into units (folders at its split level) that live on
  exactly one disk of its set; buffer for growth, moves, split and join, exclusions per source.
- Restore tab: Unraid's steps, the plan per cold disk, restore with a checksum check, the list of
  what was never backed up; a probe "what if diskN fails" at any time.
- Verify, a brake against mass deletions, dashboard tile, notifications, reminders, History & Logs.
  German when Unraid's German language pack is active.
