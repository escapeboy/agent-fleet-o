<?php

/*
|--------------------------------------------------------------------------
| Comparison pages (/compare/{slug})
|--------------------------------------------------------------------------
|
| FleetQ cells are taken from the README and the code base. Competitor cells
| only state facts checked on the tool's own public site or docs on the
| 'checked_on' date; anything not checked says "See their docs". No
| competitor prices are stated.
|
*/

$fleetq = [
    'Focus' => 'Control plane for running AI agents in production: approvals, budgets, audit trail and MCP access around your agents.',
    'Self-hosting' => 'Yes. AGPL-3.0 licensed, self-hosted for free with Docker Compose.',
    'Human approvals' => 'Approval inbox with SLA enforcement and escalation, plus human tasks inside workflows.',
    'Budget limits' => 'Credit ledger with pessimistic locks, auto-pause on overspend and project budget caps.',
    'Audit trail' => 'Activity log of every action, searchable and filterable.',
    'MCP server' => 'Built-in MCP server (AgentFleetServer) over HTTP/SSE and stdio.',
    'Bring-your-own LLM keys' => 'BYOK for Anthropic, OpenAI and Google, plus local LLMs such as Ollama, LM Studio and vLLM.',
    'Pricing model' => 'Community Edition is free to self-host. FleetQ Cloud is free to start, with paid tiers.',
];

$table = static fn (): array => array_map(
    static fn (string $label, string $cell): array => [
        'label' => $label,
        'fleetq' => $cell,
        'tool' => 'See their docs',
    ],
    array_keys($fleetq),
    array_values($fleetq),
);

$multiTable = static fn (array $tools): array => array_map(
    static fn (array $row): array => $row + [
        'tools' => array_fill_keys($tools, 'See their docs'),
    ],
    $table(),
);

return [

    'checked_on' => '2026-11-08',

    'langgraph' => [
        'tool_name' => 'LangGraph',
        'meta_title' => 'FleetQ vs LangGraph: a LangGraph alternative compared',
        'meta_description' => 'FleetQ vs LangGraph: how a self-hosted agent control plane with approvals, budgets and an MCP server compares to a code-first agent library.',
        'keywords' => 'langgraph alternative, langgraph vs fleetq, fleetq vs langgraph, agent orchestration, self-hosted ai agents',
        'h1' => 'FleetQ vs LangGraph: a control plane next to a code library',
        'intro' => [
            'LangGraph is a library from the LangChain team for building agents as graphs in code. FleetQ is a self-hosted platform for running agents in production: it gives every agent run an approval inbox, a budget, an audit trail and an MCP server, and you manage it from a web UI, a REST API or any MCP client.',
            'The two are not direct substitutes. This page explains where each one fits, so you can decide whether you need one, the other, or both.',
        ],
        'short_answer' => [
            'pick_tool' => 'Pick LangGraph if you want to write your agent logic as Python or JavaScript code, and you value a large ecosystem, a big community and a library that many teams have already used for a long time.',
            'pick_fleetq' => 'Pick FleetQ if you need the operational layer around agents: human approvals with SLAs, hard budget limits, a full activity log, bring-your-own keys and an MCP server, all self-hosted under AGPL-3.0.',
        ],
        'table' => $table(),
        'together' => null,
        'sections' => [
            [
                'heading' => 'Different layers of the stack',
                'paragraphs' => [
                    'A code library is where you describe what an agent does step by step. A control plane is where you decide who may run it, what it may spend, who must approve its actions and how you can audit what happened later. FleetQ focuses on the second job. It still ships its own agents, crews and a visual workflow builder, so you can build without writing graph code, but its main value is the governance around each run.',
                    'If your team already has agents written in code, the question is usually not which tool is better, but which layer is missing. Most teams that move agents from a prototype to production find that approvals, cost limits and audit logs take more time to build than the agent itself.',
                ],
            ],
            [
                'heading' => 'What FleetQ adds when agents go to production',
                'paragraphs' => [
                    'Every risky action can stop in an approval inbox until a person accepts or rejects it, with SLA enforcement and escalation when nobody answers in time. Spend is reserved and settled against a credit ledger with pessimistic locks, so a runaway loop pauses itself instead of draining your provider account. Every change is written to an activity log that you can search and filter.',
                    'You bring your own keys for Anthropic, OpenAI and Google, or point agents at local models through Ollama, LM Studio or vLLM. Nothing leaves your servers unless you send it.',
                ],
            ],
            [
                'heading' => 'How to choose',
                'paragraphs' => [
                    'Start from the problem you have today. If you are still exploring how an agent should reason, a code library gives you fine control. If you already know what your agents should do and now need people, money and compliance to trust them, a control plane saves you from building that layer yourself. Check the LangGraph docs for its current features, since this table only lists what we could confirm.',
                ],
            ],
        ],
        'faqs' => [
            [
                'question' => 'Is FleetQ a LangGraph alternative?',
                'answer' => 'Partly. FleetQ has its own agents, crews and visual workflows, so you can build agents without LangGraph. Its focus is the production layer: approvals, budgets, audit trail and an MCP server.',
            ],
            [
                'question' => 'Is FleetQ open source?',
                'answer' => 'Yes. The Community Edition is licensed under AGPL-3.0 and you can self-host it for free, including for commercial use.',
            ],
            [
                'question' => 'Can other tools call FleetQ?',
                'answer' => 'Yes. FleetQ exposes a REST API and a built-in MCP server over HTTP/SSE and stdio, so any MCP client can create and run agents in FleetQ.',
            ],
        ],
    ],

    'crewai' => [
        'tool_name' => 'CrewAI',
        'meta_title' => 'FleetQ vs CrewAI: a CrewAI alternative compared',
        'meta_description' => 'FleetQ vs CrewAI: compare a self-hosted agent control plane with approvals, budget limits, audit trail and MCP server to a multi-agent framework.',
        'keywords' => 'crewai alternative, crewai vs fleetq, fleetq vs crewai, multi-agent crews, self-hosted ai agents',
        'h1' => 'FleetQ vs CrewAI: running crews in production, not only building them',
        'intro' => [
            'CrewAI is a Python framework for building teams of AI agents that work together. FleetQ also has crews, with roles, goals and coordinated tasks, but it is built as a self-hosted control plane: every crew run gets approvals, a budget, an audit trail and access through an MCP server.',
            'If you are searching for a CrewAI alternative, the useful question is what you need around your crews once real users and real money depend on them.',
        ],
        'short_answer' => [
            'pick_tool' => 'Pick CrewAI if you want to define crews in Python code, and you value a large ecosystem, a big community and a framework that many developers already know well.',
            'pick_fleetq' => 'Pick FleetQ if you want crews you can manage from a web UI, API or MCP client, with human approvals, hard budget limits, a full activity log and bring-your-own keys, self-hosted under AGPL-3.0.',
        ],
        'table' => $table(),
        'together' => null,
        'sections' => [
            [
                'heading' => 'Crews are only half of the job',
                'paragraphs' => [
                    'A framework lets you describe which agent does what. In production you also need to know what a crew may spend, which of its actions need a human to sign off, and what exactly it did last Tuesday. FleetQ treats those as first-class features instead of things you add later.',
                    'In FleetQ a crew is a team of agents with roles and goals that can run tasks in sequence or in parallel. Crews plug into workflows, projects with schedules, and triggers from webhooks, email, RSS and chat tools.',
                ],
            ],
            [
                'heading' => 'What FleetQ adds around each crew',
                'paragraphs' => [
                    'Risky actions can wait in an approval inbox with SLA enforcement and escalation. Spend goes through a credit ledger with pessimistic locks and auto-pause, and projects can carry their own budget caps. Every change lands in a searchable activity log.',
                    'You choose the models. Bring your own keys for Anthropic, OpenAI and Google, or use local LLMs through Ollama, LM Studio or vLLM, so prototypes can run at zero API cost.',
                    'Crews are also reachable from outside the web UI. The REST API and the built-in MCP server let scripts, IDE assistants and other agents create crews, start runs and read results, while the same approval, budget and audit rules apply to every call.',
                ],
            ],
            [
                'heading' => 'How to choose',
                'paragraphs' => [
                    'If your team lives in Python and wants full control in code, a framework is a natural start. If you need operators, reviewers and finance to trust what agents do, a control plane closes that gap without custom glue. Check the CrewAI docs for its current features, since this table only lists what we could confirm.',
                ],
            ],
        ],
        'faqs' => [
            [
                'question' => 'Does FleetQ support multi-agent crews?',
                'answer' => 'Yes. FleetQ crews are teams of agents with roles and goals that run tasks in sequence or in parallel, and they can be used inside visual workflows.',
            ],
            [
                'question' => 'Can I self-host FleetQ?',
                'answer' => 'Yes. The Community Edition is AGPL-3.0 licensed and runs on your own servers with Docker Compose, free of charge.',
            ],
            [
                'question' => 'How does FleetQ stop agents from overspending?',
                'answer' => 'Each run reserves budget from a credit ledger with pessimistic locks. When a limit is reached the work pauses automatically, and projects can have their own budget caps.',
            ],
        ],
    ],

    'n8n' => [
        'tool_name' => 'n8n',
        'meta_title' => 'FleetQ vs n8n: an n8n alternative for AI agents',
        'meta_description' => 'FleetQ vs n8n: compare an AI agent control plane with approvals, budget limits, audit trail and a built-in MCP server to a workflow automation tool.',
        'keywords' => 'n8n alternative, n8n vs fleetq, fleetq vs n8n, ai agent workflows, self-hosted ai automation',
        'h1' => 'FleetQ vs n8n: agent-first control plane or general workflow automation',
        'intro' => [
            'n8n is a workflow automation tool that connects apps and services in visual workflows. FleetQ also has a visual workflow builder, but everything in it is built around AI agents: each run gets approvals, a budget, an audit trail and access through an MCP server.',
            'If you are looking for an n8n alternative for AI agents, this page shows where the two overlap and where they do not.',
        ],
        'short_answer' => [
            'pick_tool' => 'Pick n8n if your main job is connecting many apps with general automation, and you value a large ecosystem of integrations, a big community and a tool that has been used in production for years.',
            'pick_fleetq' => 'Pick FleetQ if agents are the core of your workflows and you need human approvals with SLAs, hard budget limits, a full activity log, bring-your-own keys and an MCP server, self-hosted under AGPL-3.0.',
        ],
        'table' => $table(),
        'together' => null,
        'sections' => [
            [
                'heading' => 'Automation tool or agent control plane',
                'paragraphs' => [
                    'General automation moves data between apps when something happens. Agent work is different: the steps are less predictable, each call costs money, and some actions should not happen without a person saying yes. FleetQ is designed for that kind of work.',
                    'FleetQ workflows are visual graphs with branching, loops and human tasks. Signals from webhooks, email, RSS and chat tools can start them, and results go out by email, Slack, Telegram or webhook.',
                ],
            ],
            [
                'heading' => 'What FleetQ adds for agent workloads',
                'paragraphs' => [
                    'Risky actions wait in an approval inbox with SLA enforcement and escalation. Spend goes through a credit ledger with pessimistic locks and auto-pause, and projects can carry their own budget caps. Every change is recorded in a searchable activity log.',
                    'You bring your own keys for Anthropic, OpenAI and Google, or run local LLMs through Ollama, LM Studio or vLLM.',
                    'Workflows are also reachable from outside the web UI. The REST API and the built-in MCP server let scripts, IDE assistants and other agents start runs and read results, while the same approval, budget and audit rules apply to every call.',
                ],
            ],
            [
                'heading' => 'How to choose',
                'paragraphs' => [
                    'If most of your work is moving records between business apps, a general automation tool is a good fit. If agents make the decisions and you need people and budgets to keep them in check, a control plane built for agents saves custom work. Check the n8n docs for its current features, since this table only lists what we could confirm.',
                ],
            ],
        ],
        'faqs' => [
            [
                'question' => 'Is FleetQ an n8n alternative?',
                'answer' => 'For AI agent workflows, yes. FleetQ has a visual workflow builder with branching, loops and human tasks, built around agents with approvals, budgets and an audit trail.',
            ],
            [
                'question' => 'Can I self-host FleetQ like n8n?',
                'answer' => 'Yes. The FleetQ Community Edition is AGPL-3.0 licensed and runs on your own servers with Docker Compose, free of charge.',
            ],
            [
                'question' => 'Does FleetQ have an MCP server?',
                'answer' => 'Yes. FleetQ ships a built-in MCP server over HTTP/SSE and stdio, so MCP clients can create, run and monitor agents and workflows.',
            ],
        ],
    ],

    'dify' => [
        'tool_name' => 'Dify',
        'meta_title' => 'FleetQ vs Dify: a self-hosted Dify alternative',
        'meta_description' => 'FleetQ vs Dify: compare an AI agent control plane with approvals, budget limits, audit trail and an MCP server to a visual AI app builder.',
        'keywords' => 'dify alternative, dify vs fleetq, fleetq vs dify, self-hosted dify, ai agent governance',
        'h1' => 'FleetQ vs Dify: governing agents in production or building AI apps',
        'intro' => [
            'Dify is a platform for building AI apps in a visual, no-code builder, with knowledge bases that let an app answer from your own documents. FleetQ is a self-hosted control plane for running AI agents in production: every run gets an approval inbox, a budget, an audit trail and access through an MCP server.',
            'If you are looking for a Dify alternative, it helps to know which job you want done first. This page explains where each tool fits, so you can decide whether you need one, the other, or both.',
        ],
        'short_answer' => [
            'pick_tool' => 'Pick Dify if you want a visual, no-code builder for AI apps with built-in document retrieval through knowledge bases, so you can ship a chatbot or assistant over your own content quickly.',
            'pick_fleetq' => 'Pick FleetQ if you need the operational layer around agents: an approval inbox with SLAs, hard budget limits with auto-pause, a full activity log, bring-your-own keys and an MCP server, all self-hosted under AGPL-3.0.',
        ],
        'table' => $table(),
        'together' => null,
        'sections' => [
            [
                'heading' => 'Where they differ',
                'paragraphs' => [
                    'An app builder is where you design what an AI app looks like to its users: the prompt, the documents it can draw on and the screen it lives in. A control plane is where you decide who may run an agent, what it may spend, which of its actions need a person to sign off and how you can audit what happened later. FleetQ focuses on the second job.',
                    'FleetQ still ships its own agents, crews and a visual workflow builder with branching, loops and human tasks, so you can build without writing code. Signals from webhooks, email, RSS and chat tools can start a run, and results go out by email, Slack, Telegram or webhook. Its main value, though, is the governance around each run.',
                ],
            ],
            [
                'heading' => 'What FleetQ adds for agents in production',
                'paragraphs' => [
                    'Risky actions wait in an approval inbox with SLA enforcement and escalation when nobody answers in time. Spend is reserved and settled against a credit ledger with pessimistic locks, so a runaway loop pauses itself instead of draining your provider account, and projects can carry their own budget caps. Every change is written to an activity log that you can search and filter.',
                    'You bring your own keys for Anthropic, OpenAI and Google, or point agents at local models through Ollama, LM Studio or vLLM. Nothing leaves your servers unless you send it.',
                    'Agents are also reachable from outside the web UI. The REST API and the built-in MCP server let scripts, IDE assistants and other agents start runs and read results, while the same approval, budget and audit rules apply to every call.',
                ],
            ],
            [
                'heading' => 'How to choose',
                'paragraphs' => [
                    'If your goal is to put an AI app in front of users quickly and let it answer from your documents, an app builder is a good fit. If agents take actions that cost money or touch real systems, and you need reviewers, operators and finance to trust them, a control plane saves you from building that layer yourself. Check the Dify docs for its current features, since this table only lists what we could confirm.',
                ],
            ],
        ],
        'faqs' => [
            [
                'question' => 'Is FleetQ a Dify alternative?',
                'answer' => 'For running agents in production, yes. FleetQ has agents, crews and a visual workflow builder, built around approvals, budgets and an audit trail. For a no-code app builder with knowledge bases, Dify is the better fit.',
            ],
            [
                'question' => 'Can I self-host FleetQ?',
                'answer' => 'Yes. The FleetQ Community Edition is AGPL-3.0 licensed and runs on your own servers with Docker Compose, free of charge.',
            ],
            [
                'question' => 'Does FleetQ have an MCP server?',
                'answer' => 'Yes. FleetQ ships a built-in MCP server over HTTP/SSE and stdio, so MCP clients can create, run and monitor agents and workflows.',
            ],
        ],
    ],

    'flowise' => [
        'tool_name' => 'Flowise',
        'meta_title' => 'FleetQ vs Flowise: a Flowise alternative compared',
        'meta_description' => 'FleetQ vs Flowise: compare an AI agent control plane with approvals, budget limits, audit trail and an MCP server to a visual LLM flow builder.',
        'keywords' => 'flowise alternative, flowise vs fleetq, fleetq vs flowise, flowise migration, import flowise flows, self-hosted ai agents',
        'h1' => 'FleetQ vs Flowise: from visual LLM flows to governed agents',
        'intro' => [
            'Flowise is a visual builder where you drag nodes onto a canvas to build chatflows and agentflows on top of large language models. FleetQ is a self-hosted control plane for running AI agents in production: every run gets an approval inbox, a budget, an audit trail and access through an MCP server.',
            'If you are looking for a Flowise alternative, or you already have flows you want to keep, this page explains where each tool fits and how to bring your existing flows into FleetQ.',
        ],
        // Optional dated notice shown under the intro. Left empty on purpose:
        // the owner sets a dated line here only after checking the Flowise
        // repository and site on that date.
        'notice' => null,
        'short_answer' => [
            'pick_tool' => 'Pick Flowise if you want a visual canvas to assemble LLM chatflows and agentflows from ready-made nodes, and your main goal is to prototype or ship a chatbot or assistant quickly.',
            'pick_fleetq' => 'Pick FleetQ if you need the operational layer around agents: an approval inbox with SLAs, hard budget limits with auto-pause, a full activity log, bring-your-own keys and an MCP server, all self-hosted under AGPL-3.0.',
        ],
        'table' => $table(),
        'together' => null,
        'sections' => [
            [
                'heading' => 'Where they differ',
                'paragraphs' => [
                    'A flow builder is where you wire up how an LLM app works: which model it calls, which prompt it uses and which documents or tools it can reach. A control plane is where you decide who may run an agent, what it may spend, which of its actions need a person to sign off and how you can audit what happened later. FleetQ focuses on the second job.',
                    'FleetQ still ships its own agents, crews and a visual workflow builder with branching, loops and human tasks, so you can build without writing code. Signals from webhooks, email, RSS and chat tools can start a run, and results go out by email, Slack, Telegram or webhook.',
                ],
            ],
            [
                'heading' => 'What FleetQ adds for agents in production',
                'paragraphs' => [
                    'Risky actions wait in an approval inbox with SLA enforcement and escalation when nobody answers in time. Spend is reserved and settled against a credit ledger with pessimistic locks, so a runaway loop pauses itself instead of draining your provider account, and projects can carry their own budget caps. Every change is written to an activity log that you can search and filter.',
                    'You bring your own keys for Anthropic, OpenAI and Google, or point agents at local models through Ollama, LM Studio or vLLM. The REST API and the built-in MCP server let scripts, IDE assistants and other agents start runs and read results, while the same approval, budget and audit rules apply to every call.',
                ],
            ],
            [
                'heading' => 'How to choose',
                'paragraphs' => [
                    'If you want to sketch an LLM app on a canvas and try it out quickly, a flow builder is a good fit. If agents take actions that cost money or touch real systems, and you need reviewers, operators and finance to trust them, a control plane saves you from building that layer yourself. Check the Flowise docs for its current features, since this table only lists what we could confirm.',
                ],
            ],
        ],
        'migration' => [
            'heading' => 'Moving your Flowise flows to FleetQ',
            'paragraphs' => [
                'You do not have to rebuild your flows by hand. In Flowise, open the chatflow or agentflow, use Export from the settings menu and save the JSON file. FleetQ detects both Agentflow V2 exports and legacy chatflow exports.',
                'Import the file through the REST API with POST /api/v1/workflows/import, with php artisan workflow:import, or with the workflow_import_yaml MCP tool. Each import creates a draft workflow and returns conversion_warnings that list the parts you need to finish by hand, such as conditions, tools, knowledge bases and credentials.',
            ],
        ],
        'faqs' => [
            [
                'question' => 'Can I import my Flowise flows into FleetQ?',
                'answer' => 'Yes. Export the chatflow or agentflow as JSON in Flowise and import it through the REST API, the workflow:import Artisan command or the workflow_import_yaml MCP tool. You get a draft workflow plus conversion_warnings for the parts that need manual follow-up.',
            ],
            [
                'question' => 'Can I self-host FleetQ?',
                'answer' => 'Yes. The FleetQ Community Edition is AGPL-3.0 licensed and runs on your own servers with Docker Compose, free of charge.',
            ],
            [
                'question' => 'Does FleetQ have an MCP server?',
                'answer' => 'Yes. FleetQ ships a built-in MCP server over HTTP/SSE and stdio, so MCP clients can create, run and monitor agents and workflows.',
            ],
        ],
    ],

    'microsoft-agent-365' => [
        'tool_name' => 'Microsoft Agent 365',
        'meta_title' => 'FleetQ vs Microsoft Agent 365: an alternative compared',
        'meta_description' => 'FleetQ vs Microsoft Agent 365: a self-hosted agent control plane with approvals in Slack or Telegram, budget caps, audit export and an MCP server.',
        'keywords' => 'microsoft agent 365 alternative, agent 365 vs fleetq, fleetq vs agent 365, self-hosted ai agent governance, ai agent approvals, open source agent control plane',
        'h1' => 'FleetQ vs Microsoft Agent 365: governing AI agents on your own terms',
        'intro' => [
            'Microsoft Agent 365 is Microsoft\'s product for registering and governing AI agents across Microsoft 365. FleetQ is a self-hosted control plane for running AI agents in production: every run gets an approval inbox, a budget, an audit trail and access through an MCP server, and it works with any model provider you choose.',
            'If you are looking for a Microsoft Agent 365 alternative, this page explains what FleetQ covers and where each product fits. Microsoft\'s own docs describe the current features, licensing and pricing of Agent 365 best, so read them alongside this page.',
        ],
        // Optional dated notice shown under the intro. Left empty on purpose:
        // the owner sets a dated line here only after checking Microsoft's
        // own site on that date.
        'notice' => null,
        'short_answer' => [
            'pick_tool' => 'Pick Microsoft Agent 365 if your organisation is standardised on Microsoft 365 and wants agent governance inside that stack, next to the identity, admin and compliance tools your team already uses there.',
            'pick_fleetq' => 'Pick FleetQ if you need the operational layer around agents on your own servers: an approval inbox with SLAs, Approve and Reject links in your own Slack or Telegram, hard budget limits with auto-pause, audit log export, bring-your-own keys and an MCP server, all under AGPL-3.0.',
        ],
        'table' => $table(),
        'together' => null,
        'sections' => [
            [
                'heading' => 'Where they differ',
                'paragraphs' => [
                    'A governance product built into a large office suite starts from the suite: its users, its admin center and its data. A self-hosted control plane starts from the agents themselves: who may run them, what they may spend, which of their actions need a person to sign off and how you can audit what happened later. FleetQ focuses on that second job and does not assume any one vendor\'s stack.',
                    'FleetQ also ships its own agents, crews and a visual workflow builder with branching, loops and human tasks. Signals from webhooks, email, RSS and chat tools can start a run, and results go out by email, Slack, Telegram or webhook.',
                ],
            ],
            [
                'heading' => 'Approvals where your team already talks',
                'paragraphs' => [
                    'Risky actions wait in an approval inbox with SLA enforcement and escalation when nobody answers in time. When a new approval arrives, FleetQ can post it to your team\'s own Slack or Telegram channel with Approve and Reject buttons. Each button is a signed link that opens a short confirm page, so a reviewer can decide from their phone without hunting through a dashboard, and nothing is approved by accident.',
                    'Only the channels your team has connected are used, and a channel that fails never blocks the approval itself: it still waits in the inbox.',
                ],
            ],
            [
                'heading' => 'Budgets, audit and models',
                'paragraphs' => [
                    'Spend is reserved and settled against a credit ledger with pessimistic locks, so a runaway loop pauses itself instead of draining your provider account, and projects can carry their own budget caps. Every change is written to an activity log that you can search, filter and export as CSV or JSON Lines for your compliance tools.',
                    'You bring your own keys for Anthropic, OpenAI and Google, or point agents at local models through Ollama, LM Studio or vLLM. The REST API and the built-in MCP server let scripts, IDE assistants and other agents start runs and read results, while the same approval, budget and audit rules apply to every call.',
                ],
            ],
            [
                'heading' => 'How to choose',
                'paragraphs' => [
                    'Start from where your agents run and who must answer for them. If your agents live inside Microsoft 365 and your admins already manage everything there, a product built into that stack is a natural fit. If you run agents on several model providers or local models, want the code and data on your own servers, and need approvals, budgets and audit export that do not depend on one vendor\'s suite, a self-hosted control plane saves you from building that layer yourself.',
                    'On pricing, the FleetQ Community Edition is free to self-host, and FleetQ Cloud is free to start with paid tiers. Compare how each product charges for the way your team works. This table only lists what we could confirm for FleetQ, so check Microsoft\'s docs for the current features, licensing and pricing of Agent 365.',
                ],
            ],
        ],
        'faqs' => [
            [
                'question' => 'Is FleetQ a Microsoft Agent 365 alternative?',
                'answer' => 'For teams that want to govern agents on their own servers, yes. FleetQ gives every agent run an approval inbox, budget limits with auto-pause, an exportable audit log and an MCP server, and it works with any model provider.',
            ],
            [
                'question' => 'Can reviewers approve agent actions from Slack or Telegram?',
                'answer' => 'Yes. FleetQ can post each new approval to your team\'s own Slack or Telegram channel with Approve and Reject buttons. Each button opens a signed confirm page, and the approval also stays in the FleetQ inbox.',
            ],
            [
                'question' => 'Can I self-host FleetQ?',
                'answer' => 'Yes. The FleetQ Community Edition is AGPL-3.0 licensed and runs on your own servers with Docker Compose, free of charge.',
            ],
        ],
    ],

    'openhands' => [
        'tool_name' => 'OpenHands',
        'meta_title' => 'FleetQ vs OpenHands: an OpenHands alternative',
        'meta_description' => 'FleetQ vs OpenHands: a self-hosted control plane with approvals in Slack or Telegram, MCP tool rules and budget caps around your coding agents.',
        'keywords' => 'openhands alternative, openhands enterprise alternative, fleetq vs openhands, coding agent governance, self-hosted ai agents',
        'h1' => 'FleetQ vs OpenHands: governing coding agents, not only running them',
        'intro' => [
            'OpenHands is an open-source project for AI coding agents, with an enterprise offering on top. FleetQ is a self-hosted control plane for running AI agents in production: every run gets an approval inbox, a budget, an audit trail and access through an MCP server, and that includes local coding agents such as Claude Code and Codex.',
            'If you are looking for an OpenHands alternative, this page explains what FleetQ covers and where each project fits. The OpenHands docs describe its current features, licensing and pricing best, so read them alongside this page.',
        ],
        'short_answer' => [
            'pick_tool' => 'Pick OpenHands if your main goal is a dedicated coding agent project and its own way of working on code fits your team. Check its docs for what the open-source project and the enterprise offering each include.',
            'pick_fleetq' => 'Pick FleetQ if you need the operational layer around agents on your own servers: an approval inbox, Approve and Reject links in your own Slack or Telegram, per-tool MCP rules, budget caps with auto-pause, an activity log, bring-your-own keys and an MCP server, all under AGPL-3.0.',
        ],
        'table' => $table(),
        'together' => null,
        'sections' => [
            [
                'heading' => 'Where they differ',
                'paragraphs' => [
                    'A coding agent project is where an agent reads, edits and tests code. A control plane is where you decide who may run an agent, which tools it may call, what it may spend, which of its actions need a person to sign off and how you can audit what happened later. FleetQ focuses on that second job, for coding agents and for every other kind of agent you run.',
                    'FleetQ can use Claude Code and Codex as local agents, next to its own agents, crews and a visual workflow builder. Claude Code agents run with a permission list built for each agent: reads are allowed, edits stay inside the run\'s working directory, shell access can be switched off per agent, and lasting extra permissions are only added after a person approves them.',
                ],
            ],
            [
                'heading' => 'Approvals and tool rules',
                'paragraphs' => [
                    'Risky actions wait in an approval inbox with SLA enforcement and escalation when nobody answers in time. When a new approval arrives, FleetQ can post it to your team\'s own Slack or Telegram channel with Approve and Reject buttons. Each button opens a signed confirm page, so a reviewer can decide from their phone, and a channel that fails never blocks the approval: it still waits in the inbox.',
                    'Every MCP tool an agent can reach has its own rule: Auto-approve, Require approval or Always deny. That lets you allow harmless lookups, stop for a person before a write, and block anything you never want an agent to touch.',
                ],
            ],
            [
                'heading' => 'Budgets, audit and models',
                'paragraphs' => [
                    'Spend is reserved and settled against a credit ledger with pessimistic locks, so a runaway loop pauses itself instead of draining your provider account, and projects can carry their own budget caps. Every change is written to an activity log that you can search and filter.',
                    'You bring your own keys for Anthropic, OpenAI and Google, or point agents at local models through Ollama, LM Studio or vLLM. The Community Edition is AGPL-3.0 licensed and self-hosted for free with Docker Compose, with no sales call needed to get started. Check the OpenHands docs for its current features, licensing and pricing, since this table only lists what we could confirm.',
                ],
            ],
        ],
        'faqs' => [
            [
                'question' => 'Is FleetQ an OpenHands alternative?',
                'answer' => 'For teams that need to govern agents on their own servers, yes. FleetQ runs local coding agents such as Claude Code and Codex next to its own agents, and gives every run approvals, budget caps, an activity log and an MCP server.',
            ],
            [
                'question' => 'Can reviewers approve agent actions from Slack or Telegram?',
                'answer' => 'Yes. FleetQ can post each new approval to your team\'s own Slack or Telegram channel with Approve and Reject buttons. Each button opens a signed confirm page, and the approval also stays in the FleetQ inbox.',
            ],
            [
                'question' => 'Can I self-host FleetQ?',
                'answer' => 'Yes. The FleetQ Community Edition is AGPL-3.0 licensed and runs on your own servers with Docker Compose, free of charge.',
            ],
        ],
    ],

    'mission-control' => [
        'tool_name' => 'Mission Control',
        'meta_title' => 'FleetQ vs Mission Control: an alternative compared',
        'meta_description' => 'FleetQ vs Mission Control: a self-hosted agent control plane with an approval inbox, budget caps, a kill switch, audit export and an MCP server.',
        'keywords' => 'mission control alternative, builderz-labs mission control, fleetq vs mission control, mission control vs fleetq, ai agent control plane, self-hosted ai agents',
        'h1' => 'FleetQ vs Mission Control: running AI agents with approvals, budgets and audit',
        'intro' => [
            'Mission Control is an open-source project from builderz-labs for working with AI agents. FleetQ is a self-hosted control plane for running AI agents in production: every run gets an approval inbox, a budget, an audit trail and access through an MCP server, and it works with any model provider you choose.',
            'If you are looking for a Mission Control alternative, this page explains what FleetQ covers and where each project fits. The Mission Control repository and docs describe its current features, license and setup best, so read them alongside this page.',
        ],
        // Optional dated notice shown under the intro. Left empty on purpose:
        // the owner sets a dated line here only after checking the project's
        // own repository on that date.
        'notice' => null,
        'short_answer' => [
            'pick_tool' => 'Pick Mission Control if its way of working with agents fits your team after you read its own repository and docs, which describe what it includes today and how you run it.',
            'pick_fleetq' => 'Pick FleetQ if you need the operational layer around agents on your own servers: an approval inbox with SLAs, Approve and Reject links in your own Slack or Telegram, hard budget limits with auto-pause, a kill switch, audit log export, bring-your-own keys and an MCP server, all under AGPL-3.0.',
        ],
        'table' => $table(),
        'together' => null,
        'sections' => [
            [
                'heading' => 'Where FleetQ focuses',
                'paragraphs' => [
                    'A control plane is where you decide who may run an agent, which tools it may call, what it may spend, which of its actions need a person to sign off and how you can audit what happened later. FleetQ focuses on that job. It also ships its own agents, crews and a visual workflow builder, and each crew member can have its own list of tools, so a researcher and a writer in the same crew do not get the same access.',
                    'FleetQ can also use Claude Code as a local agent. Local and bridge Claude Code runs start in a non-interactive permission mode with an allow and deny list built for each agent: reads are allowed, edits stay inside the run\'s working directory, and shell access can be switched off per agent.',
                ],
            ],
            [
                'heading' => 'Approvals and the kill switch',
                'paragraphs' => [
                    'Risky actions wait in an approval inbox with SLA enforcement and escalation when nobody answers in time. When a new approval arrives, FleetQ can post it to your team\'s own Slack or Telegram channel with Approve and Reject buttons. Each button opens a short confirm page, so a reviewer can decide from their phone and nothing is approved by accident.',
                    'When something goes wrong, you can stop it. Once an experiment is killed, its queued jobs are skipped instead of run, and jobs of a paused experiment are held back until it is resumed.',
                ],
            ],
            [
                'heading' => 'Budgets, audit and models',
                'paragraphs' => [
                    'Spend is reserved and settled against a credit ledger with pessimistic locks, so a runaway loop pauses itself instead of draining your provider account, and projects can carry their own budget caps. Every change is written to an activity log that you can search, filter and export as CSV or JSON Lines with OCSF fields. Teams that want records as they happen can turn on a webhook that sends each new audit entry to their own endpoints.',
                    'You bring your own keys for Anthropic, OpenAI and Google, or point agents at local models through Ollama, LM Studio or vLLM. The REST API and the built-in MCP server let scripts, IDE assistants and other agents start runs and read results.',
                ],
            ],
            [
                'heading' => 'How to choose',
                'paragraphs' => [
                    'Start from what you need around your agents. If you need people, money and compliance to trust them, list the controls you require, such as approvals, budget limits, a way to stop runs and an exportable audit log, and check each project against that list. FleetQ\'s Community Edition is free to self-host under AGPL-3.0, and FleetQ Cloud is free to start with paid tiers. This table only lists what we could confirm for FleetQ, so check the Mission Control repository and docs for its current features, license and setup.',
                ],
            ],
        ],
        'faqs' => [
            [
                'question' => 'Is FleetQ a Mission Control alternative?',
                'answer' => 'For teams that want to govern agents on their own servers, yes. FleetQ gives every agent run an approval inbox, budget limits with auto-pause, a kill switch, an exportable audit log and an MCP server, and it works with any model provider.',
            ],
            [
                'question' => 'Can reviewers approve agent actions from Slack or Telegram?',
                'answer' => 'Yes. FleetQ can post each new approval to your team\'s own Slack or Telegram channel with Approve and Reject buttons. Each button opens a confirm page, and the approval also stays in the FleetQ inbox.',
            ],
            [
                'question' => 'Can I self-host FleetQ?',
                'answer' => 'Yes. The FleetQ Community Edition is AGPL-3.0 licensed and runs on your own servers with Docker Compose, free of charge.',
            ],
        ],
    ],

    'flightdeck' => [
        'tool_name' => 'Flightdeck',
        'meta_title' => 'FleetQ vs Flightdeck: a Flightdeck alternative',
        'meta_description' => 'FleetQ vs Flightdeck: a self-hosted control plane that runs governed agents, with an approval inbox, budget caps, audit export and an MCP server.',
        'keywords' => 'flightdeck alternative, fleetq vs flightdeck, ai agent control plane, agent governance, self-hosted ai agents',
        'h1' => 'FleetQ vs Flightdeck: a control plane that also runs your agents',
        'intro' => [
            'Flightdeck is a tool that puts limits and observation around AI agents you already run. FleetQ is a self-hosted control plane that also runs the agents: its own agents, crews and workflows, plus local coding agents such as Claude Code and Codex. Every run gets an approval inbox, a budget, an audit trail and access through an MCP server.',
            'If you are looking for a Flightdeck alternative, this page explains what FleetQ covers and where each tool fits. The Flightdeck docs describe its current features, licensing and pricing best, so read them alongside this page.',
        ],
        'short_answer' => [
            'pick_tool' => 'Pick Flightdeck if you want to keep running agents the way you do today and its own way of adding limits and observation around them fits your team. Check its docs for what it currently includes.',
            'pick_fleetq' => 'Pick FleetQ if you want one place that runs agents and governs them on your own servers: an approval inbox with SLA escalation, per-tool MCP rules, per-agent budget caps, an activity log you can export, bring-your-own keys and an MCP server, all under AGPL-3.0.',
        ],
        'table' => $table(),
        'together' => null,
        'sections' => [
            [
                'heading' => 'Where they differ',
                'paragraphs' => [
                    'A layer that sits around agents you already run watches what they do and stops them when they cross a line. A control plane that runs the agents itself can do the same, and it also decides how each run starts, which model and keys it uses, which tools it may call and where its output goes. FleetQ takes the second approach, so governance is part of every run and not something added afterwards.',
                    'FleetQ runs its own agents, crews of agents that work together and workflows you build in a visual editor. It can also use Claude Code and Codex as local agents, next to everything else, under the same approvals, budgets and audit trail.',
                ],
            ],
            [
                'heading' => 'Approvals and tool rules',
                'paragraphs' => [
                    'Risky actions wait in an approval inbox until a person accepts or rejects them. Approvals have SLA enforcement and escalation when nobody answers in time, so a request that sits too long reaches someone who can decide. Workflows can also include human tasks, so a person can add input at a fixed step.',
                    'Every MCP tool an agent can reach has its own rule: Auto-approve, Require approval or Always deny. That lets you allow harmless lookups, stop for a person before a write, and block anything you never want an agent to touch.',
                ],
            ],
            [
                'heading' => 'Budgets, audit and models',
                'paragraphs' => [
                    'Each agent can carry its own budget cap, either for its whole lifetime or reset daily or monthly at UTC. On top of that, spend is reserved and settled against a credit ledger with pessimistic locks, so a runaway loop pauses itself instead of draining your provider account, and projects can carry their own budget caps.',
                    'Every change is written to an activity log that you can search, filter and export as CSV or JSONL for your own tools. You bring your own keys for Anthropic, OpenAI and Google, or point agents at local models through Ollama, LM Studio or vLLM. The Community Edition is AGPL-3.0 licensed and self-hosted for free with Docker Compose, and FleetQ Cloud is a hosted option that is free to start. Check the Flightdeck docs for its current features, licensing and pricing, since this table only lists what we could confirm.',
                ],
            ],
        ],
        'faqs' => [
            [
                'question' => 'Is FleetQ a Flightdeck alternative?',
                'answer' => 'For teams that want to run and govern agents in one place on their own servers, yes. FleetQ runs its own agents, crews and workflows plus local coding agents such as Claude Code and Codex, and gives every run approvals, budget caps, an activity log and an MCP server.',
            ],
            [
                'question' => 'Can I export the FleetQ audit log?',
                'answer' => 'Yes. The activity log can be searched and filtered in the web UI and exported as CSV or JSONL, so you can keep it in your own storage or feed it to other tools.',
            ],
            [
                'question' => 'Can I self-host FleetQ?',
                'answer' => 'Yes. The FleetQ Community Edition is AGPL-3.0 licensed and runs on your own servers with Docker Compose, free of charge. If you prefer not to run it yourself, FleetQ Cloud is free to start.',
            ],
        ],
    ],

    'crewform' => [
        'tool_name' => 'CrewForm',
        'meta_title' => 'FleetQ vs CrewForm: a CrewForm alternative compared',
        'meta_description' => 'FleetQ vs CrewForm: a self-hosted agent control plane with an approval inbox, SLA escalation, budget caps, an audit trail and an MCP server.',
        'keywords' => 'crewform alternative, crewform vs fleetq, fleetq vs crewform, ai agent teams, agent governance, self-hosted ai agents',
        'h1' => 'FleetQ vs CrewForm: running teams of AI agents with approvals and budgets',
        'intro' => [
            'CrewForm is an open-source platform for building and running teams of AI agents. FleetQ is a self-hosted control plane for running AI agents in production: every run gets an approval inbox, a budget, an audit trail and access through an MCP server, and it works with any model provider you choose.',
            'If you are looking for a CrewForm alternative, this page explains what FleetQ covers and where each project fits. The CrewForm docs describe its current features, license and pricing best, so read them alongside this page.',
        ],
        // Optional dated notice shown under the intro. Left empty on purpose:
        // the owner sets a dated line here only after checking CrewForm's
        // own site on that date.
        'notice' => null,
        'short_answer' => [
            'pick_tool' => 'Pick CrewForm if its way of building and running agent teams fits your team after you read its own docs, which describe what it includes today, how you run it and what it costs.',
            'pick_fleetq' => 'Pick FleetQ if you need the operational layer around agents on your own servers: an approval inbox with SLA escalation, Approve and Reject links in your own Slack or Telegram, hard budget limits with auto-pause, an activity log, bring-your-own keys and an MCP server, all under AGPL-3.0.',
        ],
        'table' => $table(),
        'together' => null,
        'sections' => [
            [
                'heading' => 'Where FleetQ focuses',
                'paragraphs' => [
                    'A control plane is where you decide who may run an agent, which tools it may call, what it may spend, which of its actions need a person to sign off and how you can audit what happened later. FleetQ focuses on that job. It also ships its own agents, crews of agents that work together and a visual workflow builder with branching, loops and human tasks.',
                    'FleetQ can also use Claude Code and Codex as local agents, next to its own agents and crews, under the same approvals, budgets and audit trail. Signals from webhooks, email, RSS and chat tools can start a run, and results go out by email, Slack, Telegram or webhook.',
                ],
            ],
            [
                'heading' => 'Approvals with a clear timeout rule',
                'paragraphs' => [
                    'Risky actions wait in an approval inbox with SLA enforcement and escalation when nobody answers in time. When a new approval arrives, FleetQ can post it to your team\'s own Slack or Telegram channel with Approve and Reject buttons, and the approval also stays in the inbox.',
                    'Approvals do not wait forever. Each one has a configurable approval window, and each tool has its own timeout action that decides what happens when nobody answers: deny, skip or allow. That way a quiet weekend never leaves a run stuck, and you choose per tool whether silence means no or yes.',
                ],
            ],
            [
                'heading' => 'Budgets, audit and models',
                'paragraphs' => [
                    'Spend is reserved and settled against a credit ledger with pessimistic locks, so a runaway loop pauses itself instead of draining your provider account, and projects can carry their own budget caps. Every change is written to an activity log that you can search and filter.',
                    'You bring your own keys for Anthropic, OpenAI and Google, or point agents at local models through Ollama, LM Studio or vLLM. The REST API and the built-in MCP server over HTTP/SSE and stdio let scripts, IDE assistants and other agents start runs and read results.',
                ],
            ],
            [
                'heading' => 'How to choose',
                'paragraphs' => [
                    'Start from what you need around your agents. List the controls you require, such as approvals with a known timeout rule, budget limits and an audit log, and check each project against that list. FleetQ\'s Community Edition is free to self-host under AGPL-3.0 with Docker Compose, and FleetQ Cloud is free to start with paid tiers. This table only lists what we could confirm for FleetQ, so check the CrewForm docs for its current features, license and pricing.',
                ],
            ],
        ],
        'faqs' => [
            [
                'question' => 'Is FleetQ a CrewForm alternative?',
                'answer' => 'For teams that want to run and govern agents on their own servers, yes. FleetQ runs its own agents and crews plus local coding agents such as Claude Code and Codex, and gives every run approvals, budget caps, an activity log and an MCP server.',
            ],
            [
                'question' => 'What happens when nobody answers a FleetQ approval?',
                'answer' => 'Each approval has a configurable approval window with SLA escalation. If the window passes without a decision, the tool\'s timeout action decides the outcome: deny, skip or allow.',
            ],
            [
                'question' => 'Can I self-host FleetQ?',
                'answer' => 'Yes. The FleetQ Community Edition is AGPL-3.0 licensed and runs on your own servers with Docker Compose, free of charge.',
            ],
        ],
    ],

    'opengeni' => [
        'tool_name' => 'Opengeni',
        'meta_title' => 'FleetQ vs Opengeni: an Opengeni alternative compared',
        'meta_description' => 'FleetQ vs Opengeni: a self-hosted agent control plane with tool approval rules, budget caps, a hash-chained audit log and an MCP server.',
        'keywords' => 'opengeni alternative, opengeni vs fleetq, fleetq vs opengeni, ai agent control plane, agent governance, self-hosted ai agents',
        'h1' => 'FleetQ vs Opengeni: governed AI agents on your own servers',
        'intro' => [
            'Opengeni is a project for working with AI agents. FleetQ is a self-hosted control plane for running AI agents in production: every run gets an approval inbox, a budget, an audit trail and access through an MCP server, and it works with any model provider you choose.',
            'If you are looking for an Opengeni alternative, this page explains what FleetQ covers and where each project fits. Read the Opengeni docs for its current features, license and pricing, since they describe it best.',
        ],
        // Optional dated notice shown under the intro. Left empty on purpose:
        // the owner sets a dated line here only after checking Opengeni's
        // own site on that date.
        'notice' => null,
        'short_answer' => [
            'pick_tool' => 'Pick Opengeni if its approach fits your team after you read its own docs, which describe what it includes today, how you run it and what it costs.',
            'pick_fleetq' => 'Pick FleetQ if you need the operational layer around agents on your own servers: per-tool approval rules, an approval inbox with SLA escalation, per-agent budget caps, a hash-chained audit log you can export and an MCP server, all under AGPL-3.0.',
        ],
        'table' => $table(),
        'together' => null,
        'sections' => [
            [
                'heading' => 'Approvals down to the tool call',
                'paragraphs' => [
                    'Every tool an agent can reach has its own mode: Auto-approve, Require approval or Always deny. On top of that, approval rules can look at the arguments of a single tool call, so a call whose arguments match a rule is held for a person or refused, while the same tool with harmless arguments goes ahead.',
                    'Held calls wait in an approval inbox with SLA enforcement and escalation. FleetQ can post each new approval to your team\'s own Slack or Telegram channel with Approve and Reject links that open a confirm page. Each approval has a configurable approval window, and each tool has a timeout action that decides what happens when nobody answers: deny, skip or allow.',
                ],
            ],
            [
                'heading' => 'Run control and budgets',
                'paragraphs' => [
                    'Crews of agents run as executions that you can pause and look at before they go on. Each agent can carry its own budget cap, either for its whole lifetime or reset daily or monthly at UTC.',
                    'Spend is reserved and settled against a credit ledger with pessimistic locks, so a runaway loop pauses itself instead of draining your provider account, and projects can carry their own budget caps.',
                ],
            ],
            [
                'heading' => 'An audit log you can check',
                'paragraphs' => [
                    'Every change is written to an activity log. Entries are linked into a SHA-256 hash chain per team, so a later edit or deletion of a chained row can be detected. You can search and filter the log, and export it as CSV or JSONL for your own storage and tools.',
                ],
            ],
            [
                'heading' => 'MCP and local coding agents',
                'paragraphs' => [
                    'The built-in MCP server works over HTTP/SSE and stdio, so scripts, IDE assistants and other agents can start runs and read results. FleetQ can also use Claude Code and Codex as local agents. Claude Code starts with --permission-mode dontAsk and a settings list of allowed and denied commands, so it only runs what you let it.',
                    'FleetQ\'s Community Edition is free to self-host under AGPL-3.0 with Docker Compose, and FleetQ Cloud is free to start with paid tiers. This table only lists what we could confirm for FleetQ, so check the Opengeni docs for its current features, license and pricing.',
                ],
            ],
        ],
        'faqs' => [
            [
                'question' => 'Is FleetQ an Opengeni alternative?',
                'answer' => 'For teams that want to run and govern agents on their own servers, yes. FleetQ runs its own agents and crews plus local coding agents such as Claude Code and Codex, and gives every run approvals, budget caps, an audit log and an MCP server.',
            ],
            [
                'question' => 'Can FleetQ hold a tool call based on its arguments?',
                'answer' => 'Yes. Besides the per-tool modes Auto-approve, Require approval and Always deny, approval rules can match the arguments of a tool call and either hold it for a person or refuse it.',
            ],
            [
                'question' => 'Can I self-host FleetQ?',
                'answer' => 'Yes. The FleetQ Community Edition is AGPL-3.0 licensed and runs on your own servers with Docker Compose, free of charge.',
            ],
        ],
    ],

    'paperclip' => [
        'tool_name' => 'Paperclip',
        'meta_title' => 'FleetQ vs Paperclip: a Paperclip alternative compared',
        'meta_description' => 'FleetQ vs Paperclip: a self-hosted agent control plane with tool approval rules, budget caps, a hash-chained audit log and an MCP server.',
        'keywords' => 'paperclip alternative, paperclip vs fleetq, fleetq vs paperclip, ai agent control plane, agent governance, self-hosted ai agents',
        'h1' => 'FleetQ vs Paperclip: approvals, budgets and audit for your AI agents',
        'intro' => [
            'Paperclip is a project for running AI agents. FleetQ is a self-hosted control plane for running AI agents in production: every run gets an approval inbox, a budget, an audit trail and access through an MCP server, and it works with any model provider you choose.',
            'If you are looking for a Paperclip alternative, this page explains what FleetQ covers and where each project fits. Read the Paperclip docs for its current features, license and pricing, since they describe it best.',
        ],
        // Optional dated notice shown under the intro. Left empty on purpose:
        // the owner sets a dated line here only after checking Paperclip's
        // own site on that date.
        'notice' => null,
        'short_answer' => [
            'pick_tool' => 'Pick Paperclip if its approach fits your team after you read its own docs, which describe what it includes today, how you run it and what it costs.',
            'pick_fleetq' => 'Pick FleetQ if you need the operational layer around agents on your own servers: per-tool approval rules, an approval inbox with SLA escalation, per-agent budget caps, a hash-chained audit log you can export and an MCP server, all under AGPL-3.0.',
        ],
        'table' => $table(),
        'together' => null,
        'sections' => [
            [
                'heading' => 'Approvals for each tool call',
                'paragraphs' => [
                    'Every tool an agent can reach has its own mode: Auto-approve, Require approval or Always deny. Approval rules can also look at the arguments of a single tool call, so a call whose arguments match a rule is held for a person or refused, while the same tool with harmless arguments goes ahead.',
                    'Held calls wait in an approval inbox with SLA enforcement and escalation. FleetQ can post each new approval to your team\'s own Slack or Telegram channel with Approve and Reject links that open a confirm page. Each approval has a configurable approval window, and each tool has a timeout action that decides what happens when nobody answers: deny, skip or allow.',
                ],
            ],
            [
                'heading' => 'Budgets that stop a runaway agent',
                'paragraphs' => [
                    'Each agent can carry its own budget cap, either for its whole lifetime or reset daily or monthly at UTC. Crews of agents run as executions that you can pause and look at before they go on.',
                    'Spend is reserved and settled against a credit ledger with pessimistic locks, so a runaway loop pauses itself instead of draining your provider account, and projects can carry their own budget caps.',
                ],
            ],
            [
                'heading' => 'An audit log you can verify',
                'paragraphs' => [
                    'Every change is written to an activity log. Entries are linked into a SHA-256 hash chain per team, so a later edit or deletion of a chained row can be detected. You can search and filter the log, and export it as CSV or JSONL for your own storage and tools.',
                ],
            ],
            [
                'heading' => 'MCP and local coding agents',
                'paragraphs' => [
                    'The built-in MCP server works over HTTP/SSE and stdio, so scripts, IDE assistants and other agents can start runs and read results. FleetQ can also use Claude Code and Codex as local agents. Claude Code starts with --permission-mode dontAsk and a settings list of allowed and denied commands, so it only runs what you let it.',
                    'FleetQ\'s Community Edition is free to self-host under AGPL-3.0 with Docker Compose, and FleetQ Cloud is free to start with paid tiers. This table only lists what we could confirm for FleetQ, so check the Paperclip docs for its current features, license and pricing.',
                ],
            ],
        ],
        'faqs' => [
            [
                'question' => 'Is FleetQ a Paperclip alternative?',
                'answer' => 'For teams that want to run and govern agents on their own servers, yes. FleetQ runs its own agents and crews plus local coding agents such as Claude Code and Codex, and gives every run approvals, budget caps, an audit log and an MCP server.',
            ],
            [
                'question' => 'Can FleetQ hold a tool call based on its arguments?',
                'answer' => 'Yes. Besides the per-tool modes Auto-approve, Require approval and Always deny, approval rules can match the arguments of a tool call and either hold it for a person or refuse it.',
            ],
            [
                'question' => 'Can I self-host FleetQ?',
                'answer' => 'Yes. The FleetQ Community Edition is AGPL-3.0 licensed and runs on your own servers with Docker Compose, free of charge.',
            ],
        ],
    ],

    'ai-maestro' => [
        'tool_name' => 'AI Maestro',
        'meta_title' => 'FleetQ vs AI Maestro: an AI Maestro alternative',
        'meta_description' => 'FleetQ vs AI Maestro: a self-hosted agent control plane with tool approval rules, budget caps, a hash-chained audit log and an MCP server.',
        'keywords' => 'ai maestro alternative, ai maestro vs fleetq, fleetq vs ai maestro, claude code agents, agent governance, self-hosted ai agents',
        'h1' => 'FleetQ vs AI Maestro: approvals, budgets and audit for your AI agents',
        'intro' => [
            'AI Maestro is a project for running AI agents. FleetQ is a self-hosted control plane for running AI agents in production: every run gets an approval inbox, a budget, an audit trail and access through an MCP server, and it works with any model provider you choose.',
            'If you are looking for an AI Maestro alternative, this page explains what FleetQ covers. Read the AI Maestro docs for its current features, license and pricing, since they describe it best.',
        ],
        // Optional dated notice shown under the intro. Left empty on purpose:
        // the owner sets a dated line here only after checking AI Maestro's
        // own site on that date.
        'notice' => null,
        'short_answer' => [
            'pick_tool' => 'Pick AI Maestro if its approach fits your team after you read its own docs, which describe what it includes today, how you run it and what it costs.',
            'pick_fleetq' => 'Pick FleetQ if you need the operational layer around agents on your own servers: per-tool approval rules, an approval inbox with SLA escalation, budget caps, governed Claude Code runs, a hash-chained audit log and an MCP server, all under AGPL-3.0.',
        ],
        'table' => $table(),
        'together' => null,
        'sections' => [
            [
                'heading' => 'Approvals for each tool call',
                'paragraphs' => [
                    'Every tool an agent can reach has its own mode: Auto-approve, Require approval or Always deny. Approval rules can also look at the arguments of a single tool call, so a call whose arguments match a rule is held for a person or refused, while the same tool with harmless arguments goes ahead.',
                    'Held calls wait in an approval inbox with SLA enforcement and escalation. FleetQ can post each new approval to your team\'s own Slack, Telegram or WhatsApp with Approve and Reject links that open a confirm page. Each approval has a configurable approval window, and each tool has a timeout action that decides what happens when nobody answers: deny, skip or allow.',
                ],
            ],
            [
                'heading' => 'Budgets at every level',
                'paragraphs' => [
                    'Each agent can carry its own budget cap, either for its whole lifetime or reset daily or monthly at UTC. Each team member can have a monthly spend cap, and a crew run can carry its own run budget that stops the run once it is exceeded.',
                    'Spend is reserved and settled against a credit ledger with pessimistic locks, so a runaway loop pauses itself instead of draining your provider account, and projects can carry their own budget caps.',
                ],
            ],
            [
                'heading' => 'Governed Claude Code runs',
                'paragraphs' => [
                    'FleetQ can use Claude Code as a local agent. When FleetQ starts Claude Code directly on its own host, the run starts with --permission-mode dontAsk and a settings list of allowed and denied commands, so it only runs what you let it. Runs that go through the bridge follow the Claude Code settings on the bridge machine instead, so restrict tools there. On both paths, when a crew member has a tool_allowlist, only those tools are kept in the MCP config handed to the CLI.',
                ],
            ],
            [
                'heading' => 'Audit log and MCP server',
                'paragraphs' => [
                    'Every change is written to an activity log. Entries are linked into a SHA-256 hash chain per team, so a later edit or deletion of a chained row can be detected. You can export the log as CSV or JSONL. The built-in MCP server works over HTTP/SSE and stdio, so scripts, IDE assistants and other agents can start runs and read results.',
                    'FleetQ\'s Community Edition is free to self-host under AGPL-3.0 with Docker Compose, and FleetQ Cloud is free to start with paid tiers. This page only lists what we could confirm for FleetQ, so check the AI Maestro docs for its current features, license and pricing.',
                ],
            ],
        ],
        'faqs' => [
            [
                'question' => 'Is FleetQ an AI Maestro alternative?',
                'answer' => 'For teams that want to run and govern agents on their own servers, yes. FleetQ runs its own agents and crews plus local coding agents such as Claude Code, and gives every run approvals, budget caps, an audit log and an MCP server.',
            ],
            [
                'question' => 'Can FleetQ hold a tool call based on its arguments?',
                'answer' => 'Yes. Besides the per-tool modes Auto-approve, Require approval and Always deny, approval rules can match the arguments of a tool call and either hold it for a person or refuse it.',
            ],
            [
                'question' => 'Can I self-host FleetQ?',
                'answer' => 'Yes. The FleetQ Community Edition is AGPL-3.0 licensed and runs on your own servers with Docker Compose, free of charge.',
            ],
        ],
    ],

    'hivelock' => [
        'tool_name' => 'Hivelock',
        'meta_title' => 'FleetQ vs Hivelock: a Hivelock alternative',
        'meta_description' => 'FleetQ vs Hivelock: a self-hosted agent control plane with tool approval rules, step and budget limits, a hash-chained audit log and an MCP server.',
        'keywords' => 'hivelock alternative, hivelock vs fleetq, fleetq vs hivelock, claude code agents, agent governance, self-hosted ai agents',
        'h1' => 'FleetQ vs Hivelock: approvals, limits and audit for your AI agents',
        'intro' => [
            'Hivelock is a project for running AI agents. FleetQ is a self-hosted control plane for running AI agents in production: every run gets an approval inbox, a budget, an audit trail and access through an MCP server, and it works with any model provider you choose.',
            'If you are looking for a Hivelock alternative, this page explains what FleetQ covers. Read the Hivelock docs for its current features, license and pricing, since they describe it best.',
        ],
        // Optional dated notice shown under the intro. Left empty on purpose:
        // the owner sets a dated line here only after checking Hivelock's
        // own site on that date.
        'notice' => null,
        'short_answer' => [
            'pick_tool' => 'Pick Hivelock if its approach fits your team after you read its own docs, which describe what it includes today, how you run it and what it costs.',
            'pick_fleetq' => 'Pick FleetQ if you need the operational layer around agents on your own servers: per-tool approval rules, an approval inbox with SLA escalation, step and budget limits, governed Claude Code runs, a hash-chained audit log and an MCP server, all under AGPL-3.0.',
        ],
        'table' => $table(),
        'together' => null,
        'sections' => [
            [
                'heading' => 'Approvals for each tool call',
                'paragraphs' => [
                    'Every tool an agent can reach has its own mode: Auto-approve, Require approval or Always deny. Approval rules can also look at the arguments of a single tool call, so a call whose arguments match a rule is held for a person or refused, while the same tool with harmless arguments goes ahead.',
                    'Held calls wait in an approval inbox with SLA enforcement and escalation. FleetQ can post each new approval to your team\'s own Slack, Telegram or WhatsApp with Approve and Reject links that open a confirm page. Each approval has a configurable approval window, and each tool has a timeout action that decides what happens when nobody answers: deny, skip or allow.',
                ],
            ],
            [
                'heading' => 'Limits on steps, tools and spend',
                'paragraphs' => [
                    'Execution tiers set a default max_steps for a run. A crew member\'s own max_steps overrides that default and is passed to the model gateway as the step cap. A crew member\'s tool_allowlist limits which tools that member gets at all.',
                    'Each agent can carry its own budget cap, either for its whole lifetime or reset daily or monthly at UTC. Each team member can have a monthly spend cap, and a crew run can carry its own run budget. Spend is reserved and settled against a credit ledger with pessimistic locks.',
                ],
            ],
            [
                'heading' => 'Governed Claude Code runs',
                'paragraphs' => [
                    'FleetQ can use Claude Code as a local agent. When FleetQ starts Claude Code directly on its own host, the run starts with --permission-mode dontAsk and a settings list of allowed and denied commands, so it only runs what you let it. Runs that go through the bridge follow the Claude Code settings on the bridge machine instead, so restrict tools there. On both paths, when a crew member has a tool_allowlist, only those tools are kept in the MCP config handed to the CLI.',
                ],
            ],
            [
                'heading' => 'Audit log and MCP server',
                'paragraphs' => [
                    'Every change is written to an activity log. Entries are linked into a SHA-256 hash chain per team, so a later edit or deletion of a chained row can be detected. You can export the log as CSV or JSONL. The built-in MCP server works over HTTP/SSE and stdio, so scripts, IDE assistants and other agents can start runs and read results.',
                    'FleetQ\'s Community Edition is free to self-host under AGPL-3.0 with Docker Compose, and FleetQ Cloud is free to start with paid tiers. This page only lists what we could confirm for FleetQ, so check the Hivelock docs for its current features, license and pricing.',
                ],
            ],
        ],
        'faqs' => [
            [
                'question' => 'Is FleetQ a Hivelock alternative?',
                'answer' => 'For teams that want to run and govern agents on their own servers, yes. FleetQ runs its own agents and crews plus local coding agents such as Claude Code, and gives every run approvals, budget caps, an audit log and an MCP server.',
            ],
            [
                'question' => 'Can FleetQ hold a tool call based on its arguments?',
                'answer' => 'Yes. Besides the per-tool modes Auto-approve, Require approval and Always deny, approval rules can match the arguments of a tool call and either hold it for a person or refuse it.',
            ],
            [
                'question' => 'Can I self-host FleetQ?',
                'answer' => 'Yes. The FleetQ Community Edition is AGPL-3.0 licensed and runs on your own servers with Docker Compose, free of charge.',
            ],
        ],
    ],

    'ai-agent-control-planes' => [
        'tool_name' => 'Paperclip, Boomi and Speakeasy',
        'tools' => ['Paperclip', 'Boomi', 'Speakeasy'],
        'meta_title' => 'AI agent control planes: FleetQ, Paperclip, Boomi',
        'meta_description' => 'AI agent control planes compared: how FleetQ, with approvals, budget limits, audit trail and an MCP server, sits next to Paperclip, Boomi and Speakeasy.',
        'keywords' => 'ai agent control plane, agent control plane comparison, paperclip alternative, boomi agent control plane alternative, speakeasy alternative, self-hosted ai agents',
        'h1' => 'AI agent control planes compared: FleetQ, Paperclip, Boomi and Speakeasy',
        'intro' => [
            'More and more tools describe themselves as a control plane for AI agents. The term is useful, but it covers different jobs depending on who uses it. FleetQ is a self-hosted control plane for running AI agents in production: every run gets an approval inbox, a budget, an audit trail and access through an MCP server.',
            'Paperclip, Boomi and Speakeasy each come at agents from their own starting point. This page explains what FleetQ covers, lists the questions worth asking of any control plane, and points you to each vendor\'s own docs for the details of their products.',
        ],
        'short_answer' => [
            'tool_heading' => 'When one of the others is the better fit',
            'pick_tool' => 'Pick Paperclip, Boomi or Speakeasy if its own focus matches the work you need done and it fits the tools your team already uses. Their docs describe their current features best, so read them alongside this page.',
            'pick_fleetq' => 'Pick FleetQ if you need the operational layer around agents: an approval inbox with SLAs, hard budget limits with auto-pause, a full activity log, bring-your-own keys and an MCP server, all self-hosted under AGPL-3.0.',
        ],
        'table' => $multiTable(['Paperclip', 'Boomi', 'Speakeasy']),
        'together' => null,
        'sections' => [
            [
                'heading' => 'What an agent control plane does',
                'paragraphs' => [
                    'An agent control plane sits between the people who are responsible for agents and the agents themselves. It decides who may start an agent, which tools and data an agent may reach, how much it may spend, which of its actions need a person to sign off, and how you can audit what happened later.',
                    'Products that use the label start from different places. Some grew out of integration and API work, some out of developer tooling, and some were built for agents from day one. That is why two tools called a control plane can solve quite different problems, and why a feature table only tells part of the story.',
                ],
            ],
            [
                'heading' => 'What FleetQ covers',
                'paragraphs' => [
                    'Risky actions wait in an approval inbox with SLA enforcement and escalation when nobody answers in time. Spend is reserved and settled against a credit ledger with pessimistic locks, so a runaway loop pauses itself instead of draining your provider account, and projects can carry their own budget caps. Every change is written to an activity log that you can search and filter.',
                    'FleetQ also ships its own agents, crews and a visual workflow builder with branching, loops and human tasks. You bring your own keys for Anthropic, OpenAI and Google, or point agents at local models through Ollama, LM Studio or vLLM. The REST API and the built-in MCP server let scripts, IDE assistants and other agents start runs and read results, while the same approval, budget and audit rules apply to every call.',
                ],
            ],
            [
                'heading' => 'How to choose',
                'paragraphs' => [
                    'Start from the problem you have today. Write down which agents you run, who must approve their actions, what they may spend and who needs to read the audit trail. Then ask each vendor how their product handles those points, and where you can run it.',
                    'This table only lists what we could confirm for FleetQ. Paperclip, Boomi and Speakeasy change over time, so check their own docs for current features, licensing and pricing before you decide.',
                ],
            ],
        ],
        'faqs' => [
            [
                'question' => 'What is an AI agent control plane?',
                'answer' => 'It is the layer that governs agents in production: who may run them, what they may spend, which actions need human approval and how every action is logged for audit.',
            ],
            [
                'question' => 'Can I self-host FleetQ?',
                'answer' => 'Yes. The FleetQ Community Edition is AGPL-3.0 licensed and runs on your own servers with Docker Compose, free of charge.',
            ],
            [
                'question' => 'Does FleetQ have an MCP server?',
                'answer' => 'Yes. FleetQ ships a built-in MCP server over HTTP/SSE and stdio, so MCP clients can create, run and monitor agents and workflows.',
            ],
        ],
    ],

];
