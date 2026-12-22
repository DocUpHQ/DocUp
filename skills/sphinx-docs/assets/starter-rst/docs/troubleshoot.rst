.. meta::
   :description: Find the message you see, and fix it.

Troubleshoot syncing
====================

Find the message that Ferry shows. Each entry gives the cause, then the fix.

“Permission denied”
-------------------

**Cause:** Ferry cannot read a file, or cannot write to the folder it copies to.

**Fix:** check who owns the folder, then run the sync as that person.

“Host not found”
----------------

**Cause:** the name before the colon in ``host:path`` is wrong, or that computer is off.

**Fix:** connect to it with ``ssh host`` first. When that works, sync again.

A file you deleted comes back
-----------------------------

**Cause:** the file was changed in the other folder after you deleted it. Ferry keeps the newer change.

**Fix:** delete it in both folders, then sync.

Get help
--------

If none of these match, run the sync again with ``--dry-run``, and send its output with your question.
