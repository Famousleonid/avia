# Aviatechnik Android 0.9.1 reviewer walkthrough

Local draft for version 0.9.1, versionCode 10. Use with the review credentials provided in Google Play Sign-in details after the owner confirms access and the role coverage in the [owner guide](android-google-play-review-0.9.1-10.md).

## Sign in

Aviatechnik is a workplace application for aviation maintenance work orders. Work accounts are provided by the company; there is no in-app public account registration.

1. Open Aviatechnik. Open Menu, then Login.
2. Enter `googleview@aviatechnik.ca` in Email Address and the password supplied separately in Sign-in details. Select Login. Remember Me can remain selected.
3. If Android asks for notification permission, either choice allows the work-order review to continue. Notification permission controls notifications.

Use an internet connection for server records, draft synchronization and uploads. If access is blocked, the owner must resolve it before submission; reviewers should not need to contact an employee for a one-time code or activation.

## Open the review work order

1. Select WO, select **All**, then enter `100500` in Search WO. The displayed number can be formatted as `100 500`. The default My list can be empty because this account is not the assigned owner of the demo order; All remains restricted to the approved review work order.
2. Include Done if the prepared work order is completed.
3. Open the work order. Review the details, Tasks and Parts. Process is available from the work-order details. Use the provided demo work order for changes.
4. Return to the work-order details to view photo categories. In landscape, select a category on the left and use Take photo on the right. In portrait, use the camera icon beside the category.

## Review Log Card and photos

1. Select Log Card. If a card has not yet been created, tap an available part variant to include it; for a single-part row, use + Add. Enter its Received S/N. If a card already exists, open an editable demo row instead.
2. If the row offers ASSY choices, choose an available ASSY or No ASSY to leave it without a parent assembly. Rows with no available assemblies do not show this selector; continue with the S/N and photo steps. Each included unit has its own S/N and any available ASSY selection.
3. For Photo + read, write the selected row's displayed P/N and a test S/N on a neutral sheet of paper. Hold the phone horizontally before taking the picture. Accept the picture in the system camera to return to Photo preview.
4. Select Read photo, then check the Part number and Serial number in Check photographed numbers. If recognition is unavailable or incorrect, enter the values manually. The P/N must match an available variant for that row.
5. Select Confirm and save photo to save the attachment and apply the confirmed values. Read photo alone does not save an attachment. The draft workflow and final creation of a Log Card are separate actions.
6. To test cancellation, take another picture and close its preview without confirming. In the confirmation form, Close asks whether to Discard or Keep photo.

To finish creating a Log Card, scroll to **Create Log Card**, select it, then confirm **Create**. After the saved card opens, select **All** (shown as All followed by the row count). The default **Empty** filter hides rows whose S/N is already filled; Empty 0 does not mean the saved card is empty. Check the saved P/N and S/N. If the card already exists, review its prepared rows instead of creating another card.

For an ordinary work-order category photo, use Save photo in its preview. Wait for the server response before leaving the upload. Use a horizontal picture; rotating the screen after a portrait capture does not make that file a landscape picture.

## Rotate and reopen

Open Help in Log Card or the photo preview. Help supports EN, RU, UA, HE, DE, KZ and BE; the app interface remains English. Rotate the device and use Return to work to close help.

After the server acknowledges a draft change, close and reopen the app with Remember Me selected. The authenticated session and server draft can be restored. Unconfirmed photographs are temporary and are not restored after process termination; retake an unconfirmed picture. Confirmed server attachments remain available.

## Additional sections

Use the prepared WO100500 demo dataset. The owner must verify this access in the release server environment before supplying these instructions to Google Play. Local preparation alone does not establish live access.

- Materials and the profile: open Materials or the menu item showing the user's name. Materials are read-only for this review account.
- Paint: open Paint, then WO100500. Lost displays only this account's own demo records; messaging employees is unavailable.
- Machining: open Machining and WO100500. Photos and PDFs open its prepared demo files. Machining steps retain their assigned-machinist editing rules.
- Storage: open the Storage section within WO100500. Creating new work orders/units and changing shared catalogs are unavailable to this restricted account. Log Card server drafts remain available.

The exact demo fixtures and any additional credentials belong in the relevant Sign-in details instruction set. Do not use employee credentials for these steps.
