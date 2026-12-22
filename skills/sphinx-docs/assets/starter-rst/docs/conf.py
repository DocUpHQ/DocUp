"""Sphinx configuration: https://www.sphinx-doc.org/en/master/usage/configuration.html"""

project = "Ferry user guide"
author = "The Ferry team"
copyright = "2026, The Ferry team"
language = "en"

extensions = [
    "sphinx_copybutton",
    "sphinx_design",
]

exclude_patterns = ["_build"]

html_theme = "furo"
html_title = project

# With `sphinx-build -W`, a reference to something that does not exist is an error.
nitpicky = True
