# Fixtures

- `unraid/` – handgemachte Minimalbeispiele für Parser-Tests.
- `unraid-7.4.1/` – echte Zustandsdateien aus der Test-VM (Unraid 7.4.1 mit Trial, Unraids eigenes
  emhttpd, 4 Data-Disks ohne Parity, Pools `minikeg` LUKS+ZFS und `cache` XFS): `var.ini`,
  `disks.ini`, `shares.ini`, `devs.ini` und `/proc/mdstat`, je Stufe des Disk-Tauschs:

  | Ordner | Stufe |
  |---|---|
  | `0-stopped` | Normalbetrieb, Array gestoppt (`STOPPED`, alle `DISK_OK`, nichts eingehängt) |
  | `1-normal` | Normalbetrieb |
  | `2-disk3-missing` | disk3 fehlt beim Start → `ERROR:TOO_MANY_MISSING_DISKS`, `DISK_NP_MISSING`; neue Platte in `devs.ini` |
  | `3-disk3-wrong` | neue Platte in Slot 3 zugewiesen → `DISK_WRONG`, Start wird abgelehnt |
  | `4-newconfig-stopped` | Tools → New Config (Zuordnung behalten) → `NEW_ARRAY`, alle Slots `DISK_NEW` |
  | `5-newconfig-unmountable` | gestartet: disk3 „Unmountable“, Share `media` wird trotzdem bedient |
  | `6-newconfig-formatted` | disk3 formatiert, leer, `DISK_OK` |

  Erzeugt mit `vm.sh fail-disk 3` und den WebUI-Befehlen per `emcmd` (`changeDevice`,
  `cmdInit`, `cmdStart`, `cmdFormat`). Seriennummer und GUID des Flash-Sticks sowie das
  CSRF-Token sind durch Platzhalter ersetzt.
