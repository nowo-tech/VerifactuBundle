<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Administration;

use InvalidArgumentException;
use LogicException;
use Nowo\VerifactuBundle\Exception\ChainAdministrationAccessDeniedException;
use Nowo\VerifactuBundle\Model\AeatEnvironment;
use Nowo\VerifactuBundle\Model\BillingRecord;
use Nowo\VerifactuBundle\Model\ChainVerificationResult;
use Nowo\VerifactuBundle\Model\HashChainState;

/**
 * Administration of the per-issuer hash chains (1.11): inspect the head, verify the stored chain, and the two
 * controlled write hooks the bundle already had (reset of a head, repair after SubmittedRecordNotCommittedException).
 *
 * Every call asks ChainAdministrationAccessCheckerInterface first (denied: ChainAdministrationAccessDeniedException,
 * audited). The write actions run under the issuer's chain lock, outside any transaction of the caller (LogicException
 * inside one: a later rollback would undo the change after its audit), and dispatch ChainAdministeredEvent after they
 * committed. Each issuer's chain is independent: nothing here touches another NIF.
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
interface ChainAdministrationInterface
{
    /**
     * The chain head of the issuer, or null for an empty chain.
     *
     * @throws ChainAdministrationAccessDeniedException
     */
    public function head(string $issuerNif): ?HashChainState;

    /**
     * Walks the stored chain of the issuer (needs a record store; LogicException otherwise). See ChainVerifier::verify().
     *
     * @throws ChainAdministrationAccessDeniedException
     * @throws LogicException without a record store
     */
    public function verify(string $issuerNif, ?string $anchor = null, AeatEnvironment|string|null $environment = null): ChainVerificationResult;

    /**
     * Resets the issuer's chain head (the next record starts a new chain, e.g. to move from the sandbox to production),
     * only when the head is still $expectedHeadHash (compare-and-set under the chain lock). Returns false, changing
     * nothing, when it is not (another record was chained meanwhile, or the chain is empty). Stored records are kept.
     *
     * @throws ChainAdministrationAccessDeniedException
     * @throws LogicException inside an open transaction on the chain's connection
     */
    public function resetChain(string $issuerNif, string $expectedHeadHash, string $reason = ''): bool;

    /**
     * Stores the record the AEAT received whose head did not commit (the record and answer of
     * SubmittedRecordNotCommittedException, unchanged); see BillingRecordProcessor::persistSubmittedRecord(). Returns
     * false when the head has moved to another record (the chain is forked at the AEAT: correct it by hand).
     *
     * @param array<string, mixed> $submission
     *
     * @throws ChainAdministrationAccessDeniedException
     * @throws InvalidArgumentException when the record is not an unchanged record of this configuration
     * @throws LogicException inside an open transaction on the chain's connection
     */
    public function repairSubmittedRecord(BillingRecord $record, array $submission): bool;
}
