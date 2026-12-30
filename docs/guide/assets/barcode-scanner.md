# Barcode scanner

One page for the warehouse, for handheld scanners, phones and tablets.

![The scanner page](../images/barcode-scanner.png)

The cursor is always in the scan field, so you can scan straight away. The camera button uses the device's camera and also reads the tiny Micro QR codes. It only works over [https](../install/https.md).

## Sounds

The loudspeaker opens a switch for each sound. They are kept on the device.

| Sound | When |
|---|---|
| Success | The scan worked. Two short beeps instead: it had that status already |
| Alert | Look at the screen: not on this job, out on another one, blocked or flagged by maintenance, an inspection is due |
| Error and undo | The code isn't known, or something was undone |
| Fully packed | Nothing is left to do on the job |
| Connection lost | The server doesn't answer |

## Look up

Shows what you scanned and changes nothing: where it is, where it belongs, which job it is on, faults and notes. Scan a location to see what should be there and what is somewhere else.

## Check out

![Checking out a job](../images/scanner-check-out.png)

1. Choose a job. *Going out* are the jobs of the next ten days, the soonest first; *Out now* are those with everything out.
2. Choose the status to set, e.g. *Prepping* while packing or *Dispatched* when loading.
3. Scan. The list shows what is left, which assets are on each line and the comments from the job. *All* shows the finished lines too.

- *Undo* takes back a scan.
- Something the job doesn't have on its list can be added with one tap.
- **Packing into**: scan a case first to pack into it.

### Without a code

*Pen* is for things that can't be scanned. Tap the line, tick the assets you took and confirm. Assets already chosen for the job stand first. AdamRMS never chooses for you, so the job always says which ones are out.

Sub-hired things have no asset, so you enter how many.

*Undo* also takes the asset off the job again if it was only chosen by that scan or tick.

## Check in

Just scan what comes back; you don't have to know which job it was on. It is checked in there, and you see what else went out with it, to mark missing pieces with one tap. If a unit is out on two jobs, you are told and nothing is changed; check it in on the job itself. *Undo* takes back the last scan.

Below are the jobs with something out, the ones due back first. Open one to see what is still missing from it, or to check things in with the pen.

## No connection

*Can't connect to server* covers the page while the server doesn't answer, and nothing can be scanned. It goes away by itself. Scan the last item again if it says *Scan it again*.

## An unknown code

A code that nothing uses yet can be assigned to an asset on the spot, if you have the permission. This is how you can use stickers printed beforehand.

## The scanner itself

A handheld scanner has to act like a keyboard and send *Enter* after each code. That is the normal setting of most devices.
