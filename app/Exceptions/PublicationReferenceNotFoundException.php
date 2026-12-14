<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Neither MolMeDB nor Europe PMC and CrossRef know the publication a PubMed ID
 * or DOI names. A RuntimeException, as callers of the resolver catch those.
 */
class PublicationReferenceNotFoundException extends RuntimeException {}
