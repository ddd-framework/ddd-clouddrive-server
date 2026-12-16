<?php

declare(strict_types=1);

/**
 * Settings of the drive service, read as `Config::get('CloudDrive.Server.settings')`. A deployment's file of the same
 * path (`app/config/app/CloudDrive/Server/settings.php` of the image) replaces this one whole. Secrets are never here:
 * they come from the environment (docs/operations.md).
 */
return [
    // the object store of the file bytes (Common.ObjectStorage stores, PLATFORM_STORAGE_CLOUDDRIVE_*)
    'objectStorageName' => 'clouddrive',
    // every byte between a client and the store goes through the backend (no presigned URL reaches a client, the
    // bucket needs no CORS rule and no lifecycle rule); host limits: README › "Host requirements"
    'transfer' => [
        // one request carries one part: keep it below post_max_size, client_max_body_size and memory_limit
        'partBytes' => 16 * 1024 * 1024,
        // an upload up to this size goes in one request (PUT …/uploads/{id}/content), a larger one in parts
        'singlePartMaxBytes' => 16 * 1024 * 1024,
        // lifetime of a restore grant of a working copy (I14)
        'tokenLifetimeSeconds' => 600,
        // lifetime of a delivery token (E3, K13): 60 s; the host asks for a fresh one per request, an expired one
        // answers 403 TOKEN_EXPIRED
        'deliveryTokenLifetimeSeconds' => 60,
        // a download is streamed in chunks of this size, each flushed
        'streamChunkBytes' => 1024 * 1024,
        // the path prefix of the byte routes of the service: internal only (no ingress), reached with the host's
        // credential by the host's PHP, the host's nginx (X-Accel-Redirect) and the runner's transfer proxy
        'contentPathPrefix' => '/drive-content',
    ],
    // the lifetime of an upload token and a working-copy token (docs/api.md 1.5) and the size from which the runner sends an
    // upload in parts
    'uploadUrlLifetimeSeconds' => 3600,
    'multipartThresholdBytes' => 64 * 1024 * 1024,
    // an unfinished upload or an unreferenced staged blob is swept after this many hours; a completed upload whose file
    // was never written (PENDING, no version) after this many hours without activity
    'unfinishedUploadExpiryHours' => 24,
    // the ingest of a new version (hash, scan, release) in a worker: DriveIngestVersionMessage on the transport
    // `drive_ingest` (its consumer is in docs/operations.md); false = inside the request (a stage file of tests)
    'asyncIngest' => true,
    // step 1 of a transfer (H2) as a job: DriveSpaceTransferMessage on the transport `drive_transfer`, the answer is
    // QUEUED and the feed gets TRANSFER_PREPARED; false (default) = inside the request (at most 200 nodes, 2000 files)
    'asyncTransfer' => false,
    // an access (a preview opened: VIEWED, an original downloaded: DOWNLOADED) by the same person of the same file and
    // version within this many seconds is recorded once; 0 = every grant
    'accessEventDedupSeconds' => 600,
    // accesses (VIEWED, DOWNLOADED, READ_BY_AGENT) older than this many days are deleted by app:drive:maintain;
    // 0 or null = kept as long as the space (the default; a host sets e.g. 365). Changes (created, moved, trashed …)
    // are never deleted by age.
    'accessEventRetentionDays' => 0,
    // the maintenance redoes the ingest of a version whose blob waits longer than this (a lost worker run)
    'staleIngestMinutes' => 15,
    // app:drive:maintain dispatches rescans and lost ingests to the `drive_ingest` worker, one message per version; a
    // version it dispatched is not dispatched again for this long (a lost message is sent again after it)
    'ingestDispatchLockMinutes' => 60,
    // the maintenance sends a waiting blob again only when its last ingest message was handled, or after this many
    // hours (a lost message): a backlog never grows by repeated messages for the same blob (DriveBlob::$ingestDispatchedAt)
    'ingestLostMessageHours' => 6,
    // bulk ingests (DriveIngestVersionMessage::$isBulk: the maintenance's rescans and lost ingests, many files of a
    // download job) on their own transport `drive_ingest_bulk` with its own consumer, so a person's upload never waits
    // behind them. Switch on only together with that transport and its consumer (a stamp for a transport that does
    // not exist fails the dispatch); off, every ingest takes the message's routing.
    'bulkIngestTransport' => true,
    // the job queue (drive-doctrine:// transports): a job whose handler takes the worker down (out of memory, a
    // segfault, a kill) is never counted as a failed attempt by Messenger and comes back after redeliver_timeout;
    // every fetch counts it, and a job handed out more than maxDeliveries times goes to `drive_failed` with an error
    // in the issues log (docs/operations.md › Poison messages); 0 = never
    'jobs' => [
        'maxDeliveries' => 5,
    ],
    // the job queue's codec and control (docs/operations.md › Job queue). Rows are JSON of a flat schema, signed with a
    // key derived from CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS; a row above maxRowBytes (body + headers) is never read
    // into PHP (OVERSIZED), a row older than maxMessageAgeSeconds is refused (REPLAYED), the replay ledger keeps
    // uuids replayLedgerRetentionSeconds (longer than maxMessageAgeSeconds). Deadlines of a supervised consumer
    // (app:drive:queue:supervise): fetch and ack fetchDeadlineSeconds / ackDeadlineSeconds, a handler
    // handleDeadlineSeconds of its queue (other queues: defaultHandleDeadlineSeconds); a lease past its deadline +
    // leaseGraceSeconds whose consumer has no heartbeat younger than heartbeatStaleSeconds is reaped by
    // app:drive:maintain. maxDeathsPerJob deaths of one job (originUuid) move it to drive_failed (REPEATED_WORKER_DEATH).
    'queue' => [
        'maxRowBytes' => 65536,
        'maxMessageAgeSeconds' => 7 * 86400,
        'replayLedgerRetentionSeconds' => 8 * 86400,
        'fetchDeadlineSeconds' => 10,
        'ackDeadlineSeconds' => 10,
        'handleDeadlineSeconds' => [
            'drive_ingest' => 900,
            'drive_ingest_bulk' => 1800,
            'drive_render' => 300,
            'drive_transfer' => 1800,
        ],
        'defaultHandleDeadlineSeconds' => 900,
        'leaseGraceSeconds' => 60,
        'heartbeatSeconds' => 5,
        'heartbeatStaleSeconds' => 30,
        'maxDeathsPerJob' => 3,
        // a supervisor restarts its consumer after 1 s, doubling per quick death up to restartBackoffMaxSeconds; a
        // child that ran restartBackoffResetSeconds resets it
        'restartBackoffMaxSeconds' => 60,
        'restartBackoffResetSeconds' => 600,
    ],
    // the control store of the job queue (leases, deaths, replay ledger, kills, heartbeats): a schema of the service's
    // database (its direct host, or PLATFORM_DB_DRIVE_CONTROL_HOST / _PORT / _DATABASE), reached with a role of its own
    // (PLATFORM_DB_DRIVE_CONTROL_USER / _PASSWORD) that the application role cannot write as: checked before anything
    // is consumed. Created by app:drive:schema:apply with that role. Only the stages of sharedCredentialsStages (exact,
    // or `<stage>-…`; never a `prod…` stage) may run it on the application's credentials, with a warning.
    'controlStore' => [
        'schema' => 'drive_control',
        'sharedCredentialsStages' => ['dev', 'test', 'local'],
        // the operator's assertion for a control store on ANOTHER PostgreSQL server than the application's connections
        // (or one whose server identity, pg_control_system(), the roles may not read): the application's credentials
        // reach no role of the control server (no pooler route, no login of the same name and password there). Without
        // it such a store fails closed (CONTROL_STORE_TRUST_BOUNDARY_UNVERIFIED); with it, the effective roles of the
        // application's connections that exist on the control server are still checked (docs/operations.md › Control
        // store role)
        'applicationCredentialsCannotReachControlServer' => false,
    ],
    // the malware scanner of the ingest, by name (DriveMalwareScanner::getScannerName(), or its class): 'clamscan'
    // (the module's, a process per file, settings below), 'clamd' (the module's, a running clamd, streamed; block
    // `clamd`) or a host's own scanner. Fails closed: an unknown or empty name, a scanner that
    // cannot run or times out leaves the blob SCAN_FAILED (never released; app:drive:maintain scans it again).
    // 'none' releases unscanned: development only.
    // (deprecated: `malwareScannerCommand`, a command string, is still split into words and run by the clamscan scanner)
    'malwareScanner' => 'clamd',
    'clamscan' => [
        'binary' => 'clamscan',
        // the signature directory when it is not clamscan's default (e.g. the one freshclam keeps current)
        'databaseDirectory' => null,
        // limits; with alertExceedsMax / alertEncrypted a file above them or an encrypted archive is reported (BLOCKED)
        // instead of passing unscanned
        'maxFileSize' => '2000M',
        'maxScanSize' => '4000M',
        'maxRecursion' => 16,
        'maxFiles' => 10000,
        'alertExceedsMax' => true,
        'alertEncrypted' => true,
        'timeoutSeconds' => 600,
    ],
    // `malwareScanner: clamd`: a running clamd over its socket (INSTREAM), streamed from the store: no local copy, no
    // signature load per file. The size limits mirror clamd.conf (MaxFileSize, MaxScanSize, StreamMaxLength). Unset
    // (null), each follows the largest file the drive accepts (spaceKinds `maxFileSizeBytes`, the spaces' own values,
    // a tenant's `limits.maxFileBytes`): every file a space takes is scanned, and clamd.conf must be raised to match
    // (docs/operations.md › Malware scan; /system/status names a clamd that refuses that size). A value set here wins
    // when lower: a file above it is not sent (BLOCKED with the scan-limit reason, rescanned by app:drive:maintain once
    // the limit is up). clamd.conf needs AlertExceedsMax / AlertEncrypted yes (otherwise a file beyond clamd's limits
    // passes as scanned).
    'clamd' => [
        // the address is a platform value, never set here: env CLOUDDRIVE_SERVER_CLAMD_URL, tcp://host:port (e.g.
        // tcp://clamd.clamd:3310) or unix:///path/to/clamd.sock; unset = no clamd (every scan FAILED)
        'connectTimeoutSeconds' => 5,
        // a refused connection is tried again every 2 s for this long (clamd restarting loads its signatures for
        // ~40 s); after it the scan is FAILED and the maintenance scans the blob again. 0 = no waiting
        'unreachableRetrySeconds' => 60,
        // clamd.conf MaxScanTime in seconds (clamd.conf takes milliseconds): a large file needs minutes; null = 600
        'maxScanTimeSeconds' => null,
        // the longest wait for clamd on one read or write (its answer comes after the whole stream is scanned): at least
        // maxScanTimeSeconds + 60 whatever is set here (a lower value is raised and reported); null = exactly that
        'timeoutSeconds' => null,
        'chunkBytes' => '1M',
        // e.g. '100M' to cap the scan below the drive's largest file; null = the largest file the drive accepts
        'maxFileSize' => null,
        'maxScanSize' => null,
        'streamMaxLength' => null,
        // signatures older than this (clamd's VERSION date) fail the scan; null = not checked
        'maxSignatureAgeHours' => 72,
    ],
    // PDF renditions of Office files (docx, xlsx, pptx, odt, ods, odp), so a reader sees them in the PDF viewer:
    // GET …/nodes/{id}/rendition answers READY, PENDING or FAILED; the PDF is stored next to the blob, once per
    // content. The conversion is a DriveOfficeRenditionMessage on the transport `drive_render`: route it and give it a
    // consumer whose image holds LibreOffice and fonts (README › "Office renditions"). A message routed nowhere runs
    // INSIDE THE REQUEST that asked (LibreOffice in a web process, for up to timeoutSeconds): switch this on only
    // together with the routing and the consumer.
    'officeRenditions' => [
        'enabled' => false,
        // a larger file gets no rendition (and its list item no hasPdfRendition)
        'maxSourceBytes' => 50 * 1024 * 1024,
        // one conversion is killed after this many seconds; a conversion nobody answered for twice as long is
        // dispatched again by the next request
        'timeoutSeconds' => 120,
        // only the first pages (slides, sheet pages) are converted
        'maxPages' => 300,
        // the LibreOffice binary: a plain name on /usr/local/bin:/usr/bin:/bin or an absolute path
        'binary' => 'soffice',
        // how the converter is kept away from the worker (docs/operations.md › Converter isolation):
        // 'auto' = as the converter uid when the image's runner can switch to it (SETUID / SETGID in the container's
        //          bounding set, no no_new_privs), else as the worker's uid inside the runner, with a warning in the
        //          issues log once per process;
        // 'converterUid' = only as the converter uid: without it every conversion fails (UNAVAILABLE);
        // 'sameUid' = never switch (the runner still gives a session of its own, a clean environment and kills
        //          every process the converter left);
        // 'sandbox' = a bubblewrap sandbox of its own per job (no network, the job read-only, writes in a sized tmpfs);
        //          without the sandbox in the container, renditions and text merges are off. Multi-tenant mode
        //          always uses 'sandbox' (docs/operations.md › Converter isolation › Sandbox)
        'isolation' => 'auto',
        // the runner of the image (docker/converter-runner); null = none (the converter is started directly)
        'converterRunnerBinary' => '/usr/local/libexec/clouddrive/clouddrive-converter-run',
        // words put before the binary, each a separate word (never a shell string): the host's own wrapper; with one
        // the runner never switches the uid (the wrapper may), it runs around the wrapper with the worker's uid
        'commandPrefix' => [],
        // the converter's address space cap in bytes (prlimit --as, when installed); LibreOffice reserves far more
        // than it uses, so not below 4 GiB; null = no cap
        'addressSpaceBytes' => 4 * 1024 * 1024 * 1024,
        // limits the runner sets on the converter (and on text merges, which run through the runner too): the largest
        // file it may write (RLIMIT_FSIZE), open descriptors (RLIMIT_NOFILE), processes of its uid (RLIMIT_NPROC)
        'maxFileBytes' => 512 * 1024 * 1024,
        'maxOpenFiles' => 1024,
        'maxProcesses' => 256,
        // isolation 'sandbox': the size of a rendition job's tmpfs, every write of the converter (it counts against the
        // pod's memory); in multi-tenant mode a tenant's limits.renditionScratchBytes replaces it
        'sandboxScratchBytes' => 256 * 1024 * 1024,
        // isolation 'sandbox': an absolute path to the compiled seccomp BPF program of every job (the image's refuses SysV
        // IPC and memfd_create); null = none, which multi-tenant mode refuses (renditions and merges off)
        'sandboxSeccompProgramPath' => '/usr/local/lib/clouddrive/converter-sandbox.bpf',
    ],
    // the content index (search by meaning and by exact words inside files; docs/operations.md › Content index):
    // tasks in the drive database (DriveIndexTasks), text extraction on `drive_derive`, indexing on `drive_index`, the
    // points in a Qdrant beside the service (PLATFORM_CLOUDDRIVE_QDRANT_URL), the vectors from an embedding model
    // inside the cluster (PLATFORM_CLOUDDRIVE_EMBEDDER_URL, an OpenAI-compatible /v1/embeddings). Off until `enabled`
    // (per tenant: the tenant entry's `contentIndex.enabled`) and an engine; switched off, nothing changes.
    'contentIndex' => [
        'enabled' => false,
        // none | qdrant
        'engine' => 'none',
        // the collection of a tenant is `<collectionPrefix>_<tenant id>_<slot>` (single-tenant: tenant id `default`)
        'collectionPrefix' => 'drive',
        'embedder' => [
            // none (words and names only) | openAiCompatible (TEI, vLLM, llama.cpp, Ollama) | fake (tests)
            'adapter' => 'none',
            // the name the embedder serves: Ollama / llama.cpp want it exactly (qwen3-embedding:0.6b), TEI ignores it
            'model' => 'qwen3-embedding:0.6b',
            'dimensions' => 1024,
            // put before a query / a passage (Qwen3-Embedding wants the instruction on the query only; the model's web
            // search instruction measured best on described files and on word-like queries, docs/operations.md). A change
            // needs no re-embedding: only the query side carries it, and the query vectors are cached per prefix
            'queryPrefix' => "Instruct: Given a web search query, retrieve relevant passages that answer the query\nQuery: ",
            'documentPrefix' => '',
            // whether the texts leave the cluster (a provider): then no passage gets a dense vector (only queries)
            'leavesCluster' => false,
            // seconds of one call of the index job; null = derived from the batch size (8 s per passage, at least 30 s:
            // 64 s for a batch of 8); a number set here always wins. A batch that times out is sent once more in two
            // halves before the job fails
            'timeoutSeconds' => null,
            // seconds of a search's query vector, one attempt (bounded further by meaningDeadlineMilliseconds; the
            // query vectors may have an embedder of their own: PLATFORM_CLOUDDRIVE_EMBEDDER_QUERY_URL)
            'queryTimeoutSeconds' => 6,
            // texts per call (8 holds on a CPU-only embedder: about 2 s per passage)
            'batchSize' => 8,
            // seconds one index batch may take: from the measured seconds per passage the next batch is cut to fit
            // (at least one passage), so a search on the same embedder waits behind one short batch at most (0 = off)
            'maxBatchSeconds' => 15,
        ],
        // milliseconds the meaning part of a content search may take (the query vector); past it the search answers
        // by words and name and says so (meaningSkipped, meaningSkippedReason); never an error. A repeated query is
        // answered from the cache (10 minutes); the names never wait for it
        'meaningDeadlineMilliseconds' => 1500,
        // after this many seconds without an answered query vector (or none known: a restart) the model may be
        // unloaded: the next query waits up to meaningColdDeadlineMilliseconds once (0 = off; 300 is Ollama's keep_alive)
        'meaningColdAfterIdleSeconds' => 300,
        'meaningColdDeadlineMilliseconds' => 6000,
        // an extra floor for a file found only by the meaning of its name, path, description or tags (0 = none: the
        // quality cut decides relative to the best meaning hit). 0.5 up to 3.7.x dropped every one-word cross-language
        // hit (a one-word query reaches about 0.3 to 0.45 on Qwen3-Embedding-0.6B)
        'factsMeaningScoreFloor' => 0.0,
        // passages one index job embeds for one file at most; past it the progress is stored next to the blob and the
        // file's task is queued again behind the other jobs, so a large file never holds the queue (0 = whole file)
        'maxPassagesPerTaskRun' => 64,
        // seconds one index job spends embedding at most (checked between batches; 0 = no limit): the rest of the file
        // is owed by its next run, so a slow embedder never holds the queue for a file
        'maxSecondsPerTaskRun' => 60,
        // facts first: a file's task writes its facts and every passage by its words at once (searchable by name and
        // words within one job, no passage embedded) and leaves the passages' meaning vectors to a task of scope CONTENT
        // below it; false = as up to 3.9.x (a file appears whole, when its last vector is made)
        'factsFirst' => true,
        // fresh first: a job runs the most urgent waiting task (an operator's reindex, then changes — uploads, new
        // versions, renames, texts and OCR, captions — then their vectors, then the backfill), not the one it was sent
        // for; needs the priority column (app:drive:schema:apply), without it the queue's order as before
        'freshFirst' => true,
        // hours a file counts as changed when a text or caption of its blob is indexed without a change of its own
        'freshHours' => 24,
        // no vector made twice: the facts keep their vector while their text is the same, a passage takes the vector
        // stored next to its blob, of the file's previous version or of the same passage earlier in the file
        'reuseVectors' => true,
        // the engine's floor of the dense candidates (cosine similarity); the quality cut below decides which of them
        // are hits
        'denseScoreThreshold' => 0.25,
        // the meaning candidates as an exact search finds them (3.15.6): hnswEf the breadth of the engine's graph search,
        // oversampling how many times the candidates are taken by the int8 copy of the vectors and ranked again by the
        // full ones (0 = the engine's default for either: it ranked by the int8 copy only and lost the best passage of
        // a query far from every file). exact: true compares every candidate with the full vectors (slower; for checks).
        // Measured on 60k passages, a search over all spaces: top-1 as exact 120/120, p95 6.6 ms (exact 12 ms)
        'denseSearch' => ['hnswEf' => 512, 'oversampling' => 3.0, 'exact' => false],
        // the quality cut of a content search: weak hits are left out (counted in belowCutCount, answered with
        // includeBelowCut=true). Name hits and hits holding all words (or the phrase) always pass. A hit found by
        // meaning only needs meaningMinScore and at most meaningRelativeMargin below the search's best meaning hit; a hit
        // holding some of the query's words needs minWordCoverage of them and at most maxWordCoverageGap below the best
        'qualityCut' => [
            'enabled' => true,
            'meaningMinScore' => 0.37,
            'meaningRelativeMargin' => 0.05,
            // the weak-separation guard: when a search finds only meaning hits, they stay above the cut only when the
            // best similarity stands at least meaningUncertainMinSpread (a share of the best) above the fifth best
            // meaning candidate (below the cut too) and reaches meaningUncertainBestScoreFloor; else every one goes below
            // the cut and the answer says isMeaningUncertain. 0 switches a check off; the floor is off by default (the
            // embedder's similarity scale differs: raise it for yours, above meaningMinScore)
            'meaningUncertainMinSpread' => 0.15,
            'meaningUncertainBestScoreFloor' => 0.0,
            // a weak spread empties the answer only below this best similarity; at or above it the hits keep the
            // normal cut and isMeaningUncertain is a signal only (3.15.3; 0 = the spread always empties)
            'meaningUncertainKeepMinSimilarity' => 0.48,
            // below that bar a weak spread keeps this many of the closest meaning hits as a guess (isMeaningUncertain
            // true) instead of none (3.15.5; 0 = none): a hidden right file costs more than a guess marked as one
            'meaningUncertainGuessHits' => 1,
            // beside a file found by its words (name, text, caption, translation, description), a meaning hit stays above
            // the cut only with at least this share of that file's similarity; when no word hit has a similarity, only
            // when the meaning hits stand apart (meaningUncertainMinSpread). 0 = off
            'meaningBesideWordsMinShare' => 0.9,
            // the meaning thresholds by cosine similarity (DriveNodeListItem::$meaningSimilarity, the answer's
            // bestMeaningSimilarity / meaningSimilarityAtRank5): a MEANING hit below meaningFloor lies below the cut
            // (none left above it: isMeaningUncertain); beside a file found by the query's own words a MEANING hit
            // needs meaningBesideWordsMinSimilarity; 0 = off. meaningFloor is off (3.15.2; 0.48 in 3.15.1): labelled
            // paraphrase pairs with qwen3-embedding:0.6b overlap (right files 0.28 to 0.42, wrong top hits 0.29 to 0.54);
            // set it between the bestMeaningSimilarity of known wrong and right answers once a value separates them
            'meaningFloor' => 0.0,
            // a translation hit above the cut this close by meaning makes the query a word, no typo: no spelling offer
            'translationUnderstoodMinSimilarity' => 0.0,
            // how the floor applies (3.15.2): FIXED (meaningFloor for every hit); RELATIVE (a hit needs meaningFloorMin
            // and at most meaningFloorMargin below the answer's best MEANING hit); TEXT_LENGTH (the floor rises with the
            // file's text from meaningFloorShortText, an empty text, to meaningFloor at meaningFloorFullTextCharacters:
            // short paraphrases of short files score low). meaningFloor 0 switches every mode off
            'meaningFloorMode' => 'FIXED',
            'meaningFloorMin' => 0.4,
            'meaningFloorMargin' => 0.06,
            'meaningFloorShortText' => 0.4,
            'meaningFloorFullTextCharacters' => 2000,
            'meaningBesideWordsMinSimilarity' => 0.0,
            // a one-word query of at most this many letters that names files ("lernk"): no MEANING hit above the cut
            'meaningBesideNamePrefixMaxLetters' => 5,
            // translation hits (TRANSLATED_WORDS): beside a file found by its name (EXACT_NAME, NAME_PREFIX) all go
            // below the cut (translationsBesideNameHits true keeps them); when no file matched by name or all its words,
            // at most translatedOnlyMaxHitsAboveCut stay above it, the best first (0 = no cap)
            'translationsBesideNameHits' => false,
            'translatedOnlyMaxHitsAboveCut' => 10,
            // hits holding only some of the query's words (SOME_WORDS): beside a hit of a better class or a meaning hit,
            // at most this many stay above the cut, the best first (0 = no cap)
            'someWordsMaxHitsAboveCut' => 5,
            'minWordCoverage' => 0.5,
            'maxWordCoverageGap' => 0.25,
        ],
        // passages of about `characters`, overlapping by `overlapPercent`, at most `maxPerFile` per file (the rest of a
        // long file is not indexed); the first `maxDensePerFile` get a meaning vector, the others are found by their
        // words (0 = every passage, as up to 3.9.x; about 0.5 to 1.2 s of embedder CPU per passage on 4 cores). A
        // change of `characters` or `overlapPercent` makes every vector again: keep them while a backlog drains
        'chunk' => ['characters' => 1200, 'overlapPercent' => 15, 'maxPerFile' => 400, 'maxDensePerFile' => 64],
        // a larger file gets no text (its name is still indexed)
        'maxSourceBytes' => 50 * 1024 * 1024,
        // the seconds `pdftotext` may run for one file
        'extractionTimeoutSeconds' => 60,
        // the text read from `pdftotext` at most (bytes; the process is stopped there, the text read so far is kept)
        // and the pages of a PDF it reads (`-l`): a hostile PDF cannot run the drive_derive worker out of memory
        'maxExtractedTextBytes' => 16 * 1024 * 1024,
        'maxExtractedPages' => 1000,
        // OCR of scanned PDFs: a page whose text layer has fewer than minTextLayerCharacters non-blank characters is
        // drawn by pdftoppm (resolutionDpi, grey) and read by tesseract in `languages` (traineddata of the image:
        // deu, eng; another language needs its tesseract-ocr-<lang> package), each page within pageTimeoutSeconds, at
        // most maxPages pages and maxDocumentSeconds seconds per document (the pages read so far are kept). In the
        // drive_derive consumer only, in the converter sandbox in multi-tenant mode. CPU: about 2-6 s per A4 page at
        // 200 dpi on one core; the defaults cap one document at 20 pages and 300 s. A tenant may switch it
        // (contentIndex.ocr.enabled), choose its languages and lower maxPages.
        'ocr' => [
            'enabled' => true,
            'languages' => ['deu', 'eng'],
            'maxPages' => 20,
            'resolutionDpi' => 200,
            'pageTimeoutSeconds' => 60,
            'maxDocumentSeconds' => 300,
            'minTextLayerCharacters' => 20,
        ],
        // machine captions of pictures without description (K19, K20): the host's vision model writes them, the
        // service keeps them per blob and indexes them with the file's facts. On by default; a tenant switches them
        // off with enabled false (K19 lists nothing, K20 answers 409 CAPTIONS_OFF). Needs previews (the host reads the
        // TILE or the PREVIEW).
        'captions' => [
            'enabled' => true,
            'maxCandidatesPerPage' => 200,
        ],
        // the depth of a place, first matching rule wins (keys spaceKind, audience INTERNAL / SHARED, rootFolder =
        // the name of a root folder of the space; a missing key matches every value); depth off | facts | content.
        // System folders (`work/`, `.agent/`) are never indexed (the name search still finds them).
        'depthRules' => [
            ['audience' => 'SHARED', 'depth' => 'facts'],
        ],
        'defaultDepth' => 'content',
        // the fusion of name and content hits (reciprocal rank fusion, k 60)
        'nameWeight' => 1.5,
        'contentWeight' => 1.0,
        // a task that failed this often is FAILED (reported; the reconcile run takes it up again)
        'taskMaxAttempts' => 5,
        // a task untouched this many minutes whose job was lost (RUNNING, or PENDING without an undelivered
        // `drive_index` job of its own) is dispatched again by `app:drive:maintain`, most urgent first
        'stalePendingTaskMinutes' => 30,
    ],
    // system folders of an agent workspace (root folders of a space): hidden from people's lists; `scan` whether their
    // files go through the malware scan (missing: not scanned, except `.agent`); their files expire after `expiryDays`
    // (null = never)
    // the file search beyond words and meaning (docs/api.md 4.16): query understanding, spelling, extra fields of a hit
    'search' => [
        // the languages whose type and time words a query is read for (`recognizeFilters`); English is always read.
        // Built in: de, en, fr, es, it, nl (per tenant: the tenant entry's `search.queryLanguages`)
        'queryLanguages' => ['de', 'en'],
        'spelling' => [
            // a search without hits asks the names of the searched spaces for a close spelling (pg_trgm
            // word_similarity, the trigram index of the name search); false = no `didYouMean`, no `autoCorrect`
            'enabled' => true,
            // the least word similarity of a name word to a query word (0..1; pg_trgm's own default is 0.6)
            'minWordSimilarity' => 0.5,
            // query words shorter than this are never corrected
            'minWordLength' => 4,
        ],
        // milliseconds a page's meaning hits may spend finding the sentence that matched (one embedder call for the
        // sentences of the page's passages; `meaningMatchText`, `meaningMatchRange`); 0 = off. Past it the hits come
        // without the sentence, never an error
        'meaningMatchDeadlineMilliseconds' => 300,
        // further passages of a content hit in the same file (`furtherMatches`, cut from its stored text); 0 = off
        'furtherMatchesPerHit' => 3,
        // milliseconds the further matches may spend reading the stored texts the passages did not read (a passage
        // read from its window, 3.20.0; up to `passageTextMaxBytes` each; from 3.20.1 read in the passages' round, side
        // by side with the windows); a text not read in time costs its hit the further matches only (`skippedStages`
        // FURTHER_MATCHES); 0 = only from texts the passages read
        'furtherMatchesBudgetMilliseconds' => 300,
        // the hits of a page that get their passage (each reads its window of the stored text, a few KiB, or on an
        // index point written before 3.20.0 the text's start up to `passageTextMaxBytes`); the
        // others come without `passage`, `page`, `line` (`passageOmittedReason` PAGE_LIMIT); 0 = every hit
        'passageHitsPerPage' => 20,
        // milliseconds a page's passages may spend reading their stored texts (all read at once on an s3 store, the
        // reads still running at the end are cancelled); a hit whose text came too late goes out without its passage
        // (`passageOmittedReason` BUDGET, `skippedStages` PASSAGES), never dropped. A request's `deadlineMilliseconds`
        // shortens it. 0 = no passage is read
        'passagesBudgetMilliseconds' => 1000,
        // bytes of a hit's stored text read for its passage where its index point names no window (written before
        // 3.20.0) and for further matches (at least 64 KiB): a passage past them is left out (`passageOmittedReason` READ_CAP)
        'passageTextMaxBytes' => 524288,
        // HTTP version of those reads: "1.1" each read on a connection of its own, side by side (over HTTP/2 the reads of
        // a page share one connection to the store and wait behind each other's bytes); "store" = the store's own
        // `httpVersion`
        'passageReadHttpVersion' => '1.1',
        // a search whose own ranking took this many milliseconds skips what only adds to its page: further matches,
        // the matched sentence, the places' counts and the facets (null in the answer: the screen hides them); 0 = no
        // budget. The passages of the page do not count against it
        'enrichmentBudgetMilliseconds' => 1500,
    ],
    'systemFolders' => [
        // the sandbox's scratch: not scanned (released at once), 7 days
        'work' => ['expiryDays' => 7, 'scan' => false],
        // the agent's hidden material the owner need not see (saved web pages, foreign downloads): scanned, kept
        '.agent' => ['expiryDays' => null, 'scan' => true],
    ],
    // paths never taken into a working copy commit (gitignore-like prefixes and names)
    'workingCopyExcludedNames' => ['.venv', 'node_modules', '__pycache__', '.git', '.runner', '.cache', 'mounts', 'drivespaces'],
    // what a dev workspace on production data may do with a READ_ONLY credential: reads only, no derived objects
    // (docs/api.md 1.2). Nothing to set: the kind of the credential decides.
    // the service's own: call context, operation keys, registered contexts, the change feed
    'contexts' => [
        // the audience a context names (`aud`)
        'audience' => 'clouddrive-service',
        // the longest lifetime of a context (exp - iat) and the clock skew accepted
        'maxLifetimeSeconds' => 60,
        'clockSkewSeconds' => 5,
        // a header line of this many bytes or more must be registered (POST /api/drive/contexts)
        'registrationThresholdBytes' => 6 * 1024,
    ],
    'operations' => [
        // a RUNNING operation holds its key this long; a retry after it takes the operation over
        'leaseSeconds' => 300,
        // a finished operation is kept this long, then app:drive:maintain deletes it
        'retentionDays' => 7,
    ],
    'tokens' => [
        // the longest token and file name inside a token (docs/api.md 1.5); longer is refused at issue
        'maxTokenLength' => 4096,
        'maxFileNameLength' => 255,
    ],
    // a transfer PREPARED for longer than this many minutes is reported by GET /api/drive/system/status
    'preparedTransferWarningMinutes' => 60,
    // multi-tenant mode only (docs/operations.md › Tenants › Settings)
    'tenants' => [
        // seconds one tenant's subprocess of an --all-tenants run may take before it is stopped (exit 124) and the
        // next tenant starts
        'allTenantsChildTimeoutSeconds' => 3600,
        // seconds a pod serves on the last breaker state it read while the control store cannot be read; after that
        // every breaker reads as open
        'breakerStaleServingSeconds' => 300,
    ],
    // the largest read of D4 (`maxBytes` default and ceiling)
    'maxBytesRead' => 16 * 1024 * 1024,
    // ZIP downloads of several files and folders (docs/api.md E5–E7, K18): streamed from the store, stored without
    // compression (the exact size is known up front). A selection above the limits is refused with
    // ARCHIVE_LIMIT_EXCEEDED.
    'archives' => [
        // the most files of one archive (folders count their whole subtree)
        'maxFiles' => 5000,
        // the most bytes of every file of one archive together
        'maxTotalBytes' => 10 * 1024 * 1024 * 1024,
        // the most files and folders one request selects
        'maxSelection' => 500,
        // a prepared archive is delivered until this many seconds after it was prepared
        'lifetimeSeconds' => 900,
        // the list of what the archive leaves out (blocked, not yet checked …), a text file at the archive's root
        'skippedListFileName' => '_not-included.txt',
    ],
    // previews of pictures and PDFs (docs/operations.md › Previews): WebP derivatives made after a release in a
    // `drive_render` consumer (THUMBNAIL, TILE, PREVIEW: the long edge in pixels, the WebP quality); a tenant without
    // the table DriveBlobDerivatives works as before (no previews)
    'derivatives' => [
        'enabled' => true,
        'kinds' => [
            'THUMBNAIL' => ['longEdge' => 320, 'quality' => 80],
            'TILE' => ['longEdge' => 960, 'quality' => 82],
            'PREVIEW' => ['longEdge' => 2048, 'quality' => 85],
        ],
        // a larger blob or picture gets no derivative (FAILED, never tried again)
        'maxSourceBytes' => 64 * 1024 * 1024,
        'maxSourcePixels' => 50000000,
        // a JPEG of at least twice the PREVIEW edge is decoded shrunk on load (1/2 to 1/8), so it may be larger: 200 MP
        // phone modes and 61 MP cameras (never below maxSourcePixels; at most 16384 px per side, the decoder's limit)
        'maxJpegSourcePixels' => 200000000,
        // PDFs get the kinds from page 1 (pdftoppm, an isolated process; in multi-tenant mode in a sandbox): a larger PDF
        // is skipped (no derivative, no preview fields); never more than ingest.localScratchBytes (the PDF is read whole)
        'maxPdfSourceBytes' => 512 * 1024 * 1024,
        // the seconds pdftoppm may draw page 1; past it the preview is FAILED (PDF_UNRENDERABLE), never tried again
        'pdfRenderTimeoutSeconds' => 60,
        // the longest a host may let a browser keep a derivative (its URL window, Cache-Control max-age)
        'urlWindowSeconds' => 3600,
        // backfill of pictures released before the derivatives (or whose job got lost): blobs per minute of the
        // maintenance interval; 0 = no backfill
        'backfill' => ['ratePerMinute' => 20],
        // a PENDING derivative older than this is sent again by the maintenance (at most maxAttempts jobs)
        'pendingResendSeconds' => 900,
        'maxAttempts' => 5,
        // a picture whose render process died this often (a decoder crash or time limit, the sandbox's or container's
        // memory; counted on its rows, whichever job died) is FAILED RENDER_PROCESS_DIED, never tried again; at most
        // queue.maxDeathsPerJob - 1
        'maxProcessDeaths' => 2,
        // Office documents (docx, xlsx, pptx, odt, ods, odp) get the pictures of their first page from their PDF
        // rendition, made at upload: only where officeRenditions.enabled is on (off by default; LibreOffice in the
        // sandbox), within officeRenditions.maxSourceBytes, maxPages and timeoutSeconds; a rendition that exists is
        // reused. enabled: false keeps renditions on demand only (a tenant can only switch it off). Their job waits
        // queueDelaySeconds in the queue, so the pictures and PDFs of the same upload go first.
        'office' => ['enabled' => true, 'queueDelaySeconds' => 60],
        // text, code, CSV and Markdown files: their first lines as plain text for the tile (no picture)
        'excerpt' => ['maxLines' => 8, 'maxCharacters' => 600],
    ],
    // self-healing by app:drive:maintain after an outage (docs/operations.md › Content index › Self-healing), every
    // amount per run (one run every 15 minutes):
    // - vectorsRatePerMinute: files whose index points lack a meaning vector (embedder down, or added later) queued at
    //   backfill priority, per minute of the interval (0 = off); nothing while no document embedder is configured
    // - sweepRatePerMinute: files the slow sweep looks at per minute of the interval for a missing index text or no
    //   point at all (0 = no sweep); textRequestsPerRun: text derivations it requests per run at most
    // - retryPauseHours, maxRetries: FAILED index tasks (embedder or search service down), document texts whose
    //   extraction FAILED and previews FAILED ATTEMPTS_EXHAUSTED are retried after the pause, at most maxRetries
    //   times; then final (RETRIES_EXHAUSTED). Causes of the file itself are never retried
    'heal' => [
        'vectorsRatePerMinute' => 20,
        'sweepRatePerMinute' => 20,
        'textRequestsPerRun' => 10,
        'retryPauseHours' => 6,
        'maxRetries' => 3,
    ],
];
