# Android camera preview fix — 04/Nov/2026

Status: the local camera-preview comparison and follow-up regressions are complete. Production and Google Play Console were not accessed.

Cause: portrait `DetailBody` selected the displayed photo through a hidden ViewModel `StateFlow.value` read. Once the initial remembered value was reused, the branch without a preview did not unconditionally read collected Compose photo state and could be skipped until an unrelated recomposition. Landscape also read photo busy/saved state and masked the problem.

Fix: `WorkorderDetailScreen.kt` passes `photoState.photo` explicitly into `displayedPhoto` on each composition. One source file changed and was synchronized to the canonical `avia-android` checkout. Storage, authentication, Remember me, API and schema behavior were not changed.

The original optimized APK reproduced the problem: no preview in a >12-second observation with an already-written JPEG; rotating then showed it in 1.579 seconds. The corrected optimized APK showed previews without post-Done rotation in 4.219 and 5.453 seconds for portrait captures and 7.015 seconds for landscape. Portrait Save stayed disabled, help and later rotation preserved the exact JPEG, canceling Retake kept the previous frame, and explicit Discard removed it. These are local emulator automation measurements, not physical-camera benchmarks.

After the user-requested PC reboots, the follow-up used existing local WO100000 (ID412, manual95 / 32-11-14RM), its real seven-group Log Card template, a separate temporary QA user, and isolated local media storage. Server draft S/N and explicit No ASSY survived help and rotation. Nameplate preview, Read photo/manual confirmation, P/N/S/N preservation, explicit discard, confirmed WO photo save, saved-photo viewer help, and authenticated download of the actual landscape JPEG passed. Help caused no API writes. No external OCR service was tested. The system notification permission remained enabled through the application flow.

The first explicit WO Save committed one photo on the local server, but its approximately 12-second response exceeded the client's wait and left the exact JPEG in preview. An explicit retry confirmed the same media ID without a duplicate; only then was the temporary JPEG removed. The new second photo in Machining was opened separately, and help preserved that page. Slow-host upload latency remains a release-test observation, not a physical-device performance result.

The original 15 media records, 6 TDR records, absent saved Log Card, WO row and media sequences were preserved. Temporary QA data were removed, and all 139 table row counts again matched the supplied production dump locally. Owned emulator/API ports were closed. Earlier Open Server/Redis startup failures, slow emulator boot, a PHP bootstrap exceeding its 60-second limit, and inherited test-harness label encoding were recorded separately from the confirmed Compose defect. Rare read-only loopback health requests kept the QA API warm during the follow-up.

All 79 canonical source files still matched the fixed build. The same build's 47 JVM/R8 tests passed; full release lint had zero errors. Those tests were reused from the unchanged build rather than rerun during emulator QA.

Private final evidence: `storage/app/codex/android-camera-preview-wo100000-20261104/verification.json`. Original comparison: `storage/app/codex/android-camera-preview-fix-20261104/`. Corrected local-only APK SHA256: `4714eaf2b007f332dd9417c8757648ac2fa75e6033e79f051e5292707e2309e5`.

The optimized, non-debuggable 0.9.1(10) APK uses only `https://127.0.0.1:8443/api/android/` with a QA-only local CA and is not for Play upload. No new production AAB, commit or push was performed. A production AAB rebuild and the remaining physical-device/Play release checks are separate steps; this report does not establish overall release readiness.
