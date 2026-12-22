.. meta::
   :description: Install Ferry and sync your first folder in about five minutes.

Get started with Ferry
======================

In this guide, you install Ferry and sync a folder of photos to a second folder. It takes about five minutes.

Before you start
----------------

- A computer that runs macOS, Linux or Windows.
- A folder with a few files in it. The examples use ``photos``.

Step 1: Install Ferry
---------------------

Choose your system:

.. tab-set::

   .. tab-item:: macOS

      .. code-block:: bash

         brew install ferry

   .. tab-item:: Linux

      .. code-block:: bash

         sudo apt install ferry

   .. tab-item:: Windows

      .. code-block:: powershell

         winget install ferry

To check that it worked, ask Ferry for its version:

.. code-block:: bash

   ferry --version

.. code-block:: text

   ferry 2.4.0

Step 2: See what a sync would do
--------------------------------

Run the sync with ``--dry-run`` first. Ferry lists the changes and makes none of them:

.. code-block:: bash

   ferry sync --dry-run photos backup

.. code-block:: text

   would copy  photos/beach.jpg
   would copy  photos/garden.jpg
   2 files to copy, 0 to delete

Step 3: Sync the folders
------------------------

.. code-block:: bash

   ferry sync photos backup

Ferry copies both files. The two folders are now the same:

.. image:: images/sync.svg
   :alt: Two folders, photos and backup, with an arrow in each direction between them.

.. note::

   Ferry works in both directions. A file you add to ``backup`` is copied to ``photos`` the next time you sync.

Skip files you do not need
--------------------------

To leave files out of every sync, list them in ``ferry.yaml``, at the top of the folder:

.. code-block:: yaml
   :caption: ferry.yaml
   :emphasize-lines: 1-3

   exclude:
     - "*.tmp"
     - drafts/
   retention:
     days: 30

Next steps
----------

- :doc:`Restore a file from a snapshot <restore-a-file>`: undo a change that a sync made.
- :doc:`ferry sync <ferry-sync>`: every option, such as ``--max-size``.
