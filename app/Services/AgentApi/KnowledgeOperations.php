<?php

namespace App\Services\AgentApi;

use App\Models\Agent;
use App\Models\KbItem;
use App\Models\KnowledgeBase;
use App\Models\Run;
use App\Services\Knowledge\KnowledgeService;
use App\Services\Knowledge\SkillLibrary;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use RuntimeException;

/**
 * Knowledge-base and skills endpoints. No KB logic lives here: everything is delegated to
 * KnowledgeService / SkillLibrary, which check grants and audit. Content is labelled untrusted.
 */
class KnowledgeOperations
{
    public function __construct(protected AgentOperations $ops) {}

    protected function service(): KnowledgeService
    {
        return app(KnowledgeService::class);
    }

    /** Run a knowledge-service call and translate its failures into API errors. */
    protected function guard(Closure $fn): mixed
    {
        try {
            return $fn();
        } catch (AgentApiException $e) {
            throw $e;
        } catch (AuthorizationException $e) {
            throw new AgentApiException(403, 'forbidden', $e->getMessage() ?: 'You do not have access to this knowledge base.');
        } catch (ModelNotFoundException $e) {
            throw new AgentApiException(404, 'not_found', 'Not found.');
        } catch (RuntimeException $e) {
            if ($e->getMessage() === 'Not implemented') {
                throw new AgentApiException(501, 'not_implemented', 'Not implemented.');
            }
            throw new AgentApiException(403, 'forbidden', $e->getMessage());
        }
    }

    public function resolveKb(int|string $ref): KnowledgeBase
    {
        $kb = (is_int($ref) || ctype_digit((string) $ref))
            ? KnowledgeBase::find((int) $ref)
            : KnowledgeBase::where('slug', (string) $ref)->first();
        if (! $kb) {
            throw new AgentApiException(404, 'not_found', 'Knowledge base not found.');
        }

        return $kb;
    }

    protected function optionalRun(Agent $agent, array $d): ?Run
    {
        return ! empty($d['run_id']) ? $this->ops->ownRun($agent, (int) $d['run_id']) : null;
    }

    public function list(Agent $agent): array
    {
        return ['knowledge_bases' => $this->guard(fn () => $this->service()->listFor($agent->member))];
    }

    public function search(Agent $agent, array $in): array
    {
        $d = $this->ops->validate($in, [
            'q' => ['required', 'string', 'max:500'], 'kb' => ['nullable'], 'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'run_id' => ['nullable', 'integer'],
        ]);
        $kb = isset($d['kb']) && $d['kb'] !== '' ? $this->resolveKb($d['kb']) : null;
        $run = $this->optionalRun($agent, $d);
        $results = $this->guard(fn () => $this->service()->search($agent->member, $kb, $d['q'], (int) ($d['limit'] ?? 8), $run));

        return ['results' => $results, 'untrusted' => true];
    }

    public function readItem(Agent $agent, int|string $kbRef, int $itemId, array $in = []): array
    {
        $kb = $this->resolveKb($kbRef);
        $item = KbItem::where('knowledge_base_id', $kb->id)->find($itemId);
        if (! $item) {
            throw new AgentApiException(404, 'not_found', 'Item not found.');
        }
        $run = $this->optionalRun($agent, $this->ops->validate($in, ['run_id' => ['nullable', 'integer']]));

        return ['item' => $this->guard(fn () => $this->service()->readItem($agent->member, $item, $run)), 'untrusted' => true];
    }

    public function writeItem(Agent $agent, int|string $kbRef, ?int $itemId, array $in): array
    {
        $kb = $this->resolveKb($kbRef);
        $item = null;
        if ($itemId !== null) {
            $item = KbItem::where('knowledge_base_id', $kb->id)->find($itemId);
            if (! $item) {
                throw new AgentApiException(404, 'not_found', 'Item not found.');
            }
        }
        $d = $this->ops->validate($in, [
            'title' => [$item ? 'nullable' : 'required', 'string', 'max:250'],
            'body' => ['required', 'string', 'max:200000'],
            'run_id' => ['nullable', 'integer'],
        ]);
        $run = $this->optionalRun($agent, $d);
        $saved = $this->guard(fn () => $this->service()->writeItem($agent->member, $kb, $d['title'] ?? $item->title, $d['body'], $item, $run));

        return ['item' => [
            'id' => $saved->id, 'kb_id' => $saved->knowledge_base_id, 'title' => $saved->title, 'kind' => $saved->kind,
            'updated_at' => $saved->updated_at?->toIso8601String(),
        ]];
    }

    public function requestAccess(Agent $agent, int|string $kbRef, array $in): array
    {
        $kb = $this->resolveKb($kbRef);
        $d = $this->ops->validate($in, ['access' => ['required', 'in:read,write'], 'reason' => ['required', 'string', 'max:2000'], 'run_id' => ['nullable', 'integer']]);
        $run = $this->optionalRun($agent, $d);
        $approval = $this->guard(fn () => $this->service()->requestAccess($agent->member, $kb, $d['access'], $d['reason'], $run));

        return ['approval' => ['id' => $approval->id, 'status' => $approval->status]];
    }

    public function skills(Agent $agent): array
    {
        return ['skills' => $this->guard(fn () => app(SkillLibrary::class)->attachedTo($agent)), 'untrusted' => true];
    }

    public function skill(Agent $agent, string $slug): array
    {
        $skill = $this->guard(fn () => app(SkillLibrary::class)->fetch($agent, $slug));
        if (! $skill) {
            throw new AgentApiException(404, 'not_found', 'Skill not attached to this agent.');
        }

        return ['skill' => $skill, 'untrusted' => true];
    }
}
