.. meta::
   :description: Get back a file that a sync deleted or replaced.

Restore a file from a snapshot
==============================

Before Ferry deletes or replaces a file, it keeps a **snapshot**: a copy of the file as it was. Restore a snapshot to get the file back.

Before you begin
----------------

- You need the folder that the file was in.
- Ferry keeps each snapshot for 30 days, unless ``retention.days`` in ``ferry.yaml`` says otherwise.

Restore the file
----------------

#. List the snapshots of the file:

   .. code-block:: bash

      ferry snapshot list photos/beach.jpg

#. Restore the one you want, by its number:

   .. code-block:: bash

      ferry snapshot restore 14

#. Open the file to check that it is the version you wanted.

.. warning::

   Restoring replaces the file that is there now. To keep both, add ``--to beach-old.jpg`` to the command in step 2.

If the file is not in the list
------------------------------

Its snapshots are older than the retention time, and Ferry has removed them. Look in your own backups instead.

Related tasks
-------------

- :doc:`Troubleshoot syncing <troubleshoot>`: when a sync stops before it finishes.
- :ref:`ferry sync <ferry-sync-options>`: preview a sync with ``--dry-run``.
