/**
 * WPiko AI Chatbot - Models Information Handler
 * Displays detailed model information when users select models in the Responses API section
 * GPT-6 family details checked against OpenAI Models documentation on September 30, 2026
 * GPT-6.1 Terra details checked against OpenAI Models and Pricing documentation on October 28, 2026
 * GPT-6.2 details checked against OpenAI Models documentation on November 21, 2026
 * GPT-6.3 Astra details checked against OpenAI Models and Pricing documentation on December 25, 2026
 */

jQuery(document).ready(function ($) {

    // Model information. "bestFor" is WPiko's own advice for website chatbots, shown
    // under the model dropdown. The prices it mentions are checked against the price
    // table in tests/usage-tracking.php.
    const modelsData = {
        'gpt-6.3-astra': {
            displayName: 'GPT-6.3 Astra',
            description: 'Flagship model for complex coding, visual design, research, and professional work',
            bestFor: 'the most demanding questions, at a high cost per reply.',
            contextWindow: '1,050,000',
            maxOutputTokens: '128,000'
        },
        'gpt-6.2-astra': {
            displayName: 'GPT-6.2 Astra',
            description: 'Previous flagship model for demanding reasoning, coding, and document work',
            bestFor: 'existing setups. GPT-6.3 Astra is newer at the same price.',
            contextWindow: '1,050,000',
            maxOutputTokens: '128,000'
        },
        'gpt-6.2-sol': {
            displayName: 'GPT-6.2 Sol',
            description: 'General-purpose model for everyday work, coding, and agent workflows',
            bestFor: 'harder questions, at a moderate price.',
            contextWindow: '1,050,000',
            maxOutputTokens: '128,000'
        },
        'gpt-6-astra': {
            displayName: 'GPT-6 Astra',
            description: 'Earlier flagship model for complex reasoning, coding, research, and document creation',
            bestFor: 'existing setups. GPT-6.3 Astra is newer and costs less.',
            contextWindow: '1,050,000',
            maxOutputTokens: '128,000'
        },
        'gpt-6.1-sol': {
            displayName: 'GPT-6.1 Sol',
            description: 'Near-Astra performance for complex coding, computer use, and professional work at a lower cost',
            bestFor: 'existing setups. GPT-6.2 Sol is newer at the same price.',
            contextWindow: '1,050,000',
            maxOutputTokens: '128,000'
        },
        'gpt-6.1-terra': {
            displayName: 'GPT-6.1 Terra',
            description: 'Fast, efficient model for visual reasoning, precise computer use, and clear, natural writing',
            bestFor: 'clear, natural answers, at a lower price than GPT-6.2 Sol.',
            contextWindow: '1,050,000',
            maxOutputTokens: '128,000'
        },
        'gpt-6-sol': {
            displayName: 'GPT-6 Sol',
            description: 'Built for complex coding and agentic workflows',
            bestFor: 'existing setups. GPT-6.2 Sol is newer at the same price.',
            contextWindow: '1,050,000',
            maxOutputTokens: '128,000'
        },
        'gpt-6-luna': {
            displayName: 'GPT-6 Luna',
            description: 'Efficient model for focused, high-volume tasks',
            bestFor: 'most website chatbots, at the lowest price.',
            contextWindow: '1,050,000',
            maxOutputTokens: '128,000'
        },
        'gpt-5.6-sol': {
            displayName: 'GPT-5.6 Sol',
            description: 'Frontier GPT-5.6 model for complex professional work',
            bestFor: 'existing setups. GPT-6.2 Sol is newer and costs less.',
            contextWindow: '1,050,000',
            maxOutputTokens: '128,000'
        },
        'gpt-5.6-terra': {
            displayName: 'GPT-5.6 Terra',
            description: 'GPT-5.6 model that balances intelligence and cost',
            bestFor: 'existing setups. GPT-6.1 Terra is newer and costs less.',
            contextWindow: '1,050,000',
            maxOutputTokens: '128,000'
        },
        'gpt-5.6-luna': {
            displayName: 'GPT-5.6 Luna',
            description: 'GPT-5.6 model optimized for cost-sensitive, high-volume workloads',
            bestFor: 'existing setups. GPT-6 Luna is newer and costs less.',
            contextWindow: '1,050,000',
            maxOutputTokens: '128,000'
        },
        'gpt-5.5-2026-04-23': {
            displayName: 'GPT-5.5',
            description: 'GPT-5.5 model for advanced reasoning, coding, and professional workflows',
            bestFor: 'existing setups. GPT-6.2 Sol is newer and costs less.',
            contextWindow: '1,050,000',
            maxOutputTokens: '128,000'
        },
        'gpt-5.4': {
            displayName: 'GPT-5.4',
            description: 'GPT-5.4 model for agentic, coding, and professional workflows',
            bestFor: 'existing setups. GPT-6.2 Sol is newer and costs less.',
            contextWindow: '1,050,000',
            maxOutputTokens: '128,000'
        },
        'gpt-5.4-mini': {
            displayName: 'GPT-5.4 Mini',
            description: 'Strong mini GPT-5.4 model for coding, computer use, and subagents',
            bestFor: 'existing setups. GPT-6 Luna is newer and costs less.',
            contextWindow: '400,000',
            maxOutputTokens: '128,000'
        },
        'gpt-5.2': {
            displayName: 'GPT-5.2',
            description: 'GPT-5.2 model for coding and agentic tasks',
            bestFor: 'existing setups. GPT-6.1 Terra is newer and costs less.',
            contextWindow: '400,000',
            maxOutputTokens: '128,000'
        }
    };

    /**
     * Generate HTML for model information display
     */
    function generateModelInfoHTML(modelKey, hasPrice) {
        const model = modelsData[modelKey];
        if (!model) {
            return '<div class="wpiko-chatbot-model-info-box"><div class="wpiko-chatbot-info-content"><p>Model information not available.</p></div></div>';
        }

        return `
            <div class="wpiko-chatbot-model-info-box wpiko-model-details">
                <div class="wpiko-chatbot-info-icon">
                    <span class="dashicons dashicons-info"></span>
                </div>
                <div class="wpiko-chatbot-info-content">
                    <div class="wpiko-model-header">
                        <h4>${model.displayName}</h4>
                    </div>
                    
                    <div class="wpiko-model-description">
                        <p>${model.description}</p>
                    </div>

                    <div class="wpiko-model-specs">
                        <div class="wpiko-model-spec-grid">
                            <div class="wpiko-spec-item">
                                <span class="wpiko-spec-label">Context Window</span>
                                <span class="wpiko-spec-value">${model.contextWindow} tokens</span>
                            </div>
                            <div class="wpiko-spec-item">
                                <span class="wpiko-spec-label">Max Output</span>
                                <span class="wpiko-spec-value">${model.maxOutputTokens} tokens</span>
                            </div>
                            ${hasPrice ? `
                            <div class="wpiko-spec-item">
                                <span class="wpiko-spec-label">Input / Output per 1M</span>
                                <span class="wpiko-spec-value wpiko-model-price"></span>
                            </div>
                            ` : ''}
                        </div>
                    </div>

                    <div class="wpiko-model-footer">
                        <p class="wpiko-model-footer-text">
                            <span class="dashicons dashicons-external"></span>
                            <a href="https://developers.openai.com/api/docs/models/compare" target="_blank" rel="noopener">
                                View Comparison Table
                            </a>
                        </p>
                    </div>
                </div>
            </div>
        `;
    }

    /**
     * Update model information display
     */
    function updateModelInfo($modelSelect) {
        const model = modelsData[$modelSelect.val()];
        $('#wpiko-model-best-for').prop('hidden', !model).find('span').text(model ? model.bestFor : '');

        let $modelInfoContainer = $('#wpiko-responses-model-info');

        if (!$modelInfoContainer.length) {
            // Create the container if it doesn't exist
            if ($modelSelect.length) {
                const $parentTd = $modelSelect.closest('td');
                if ($parentTd.length) {
                    $parentTd.append('<div id="wpiko-responses-model-info"></div>');
                    $modelInfoContainer = $('#wpiko-responses-model-info');
                }
            }
        }

        if ($modelInfoContainer.length) {
            const price = $modelSelect.find(':selected').attr('data-token-price');
            const modelInfoHTML = generateModelInfoHTML($modelSelect.val(), Boolean(price));
            $modelInfoContainer.html(modelInfoHTML);
            $modelInfoContainer.find('.wpiko-model-price').text(price || '');
        } else {
            console.warn('Wpiko Models Info: Could not find or create model info container');
        }
    }

    /**
     * Initialize model information display
     */
    function initializeModelInfo() {
        const $modelSelect = $('#responses_model');

        if ($modelSelect.length) {
            // Show info for initially selected model
            if ($modelSelect.val()) {
                updateModelInfo($modelSelect);
            }

            // Handle model selection changes
            $modelSelect.on('change', function () {
                updateModelInfo($modelSelect);

                // Add a subtle animation
                $('#wpiko-responses-model-info').hide().fadeIn(300);
            });
        }
    }

    /**
     * Initialize everything when the Responses API section is visible
     */
    function initializeWhenResponsesVisible() {
        const $responsesSection = $('#responses-api-settings');

        if ($responsesSection.is(':visible')) {
            initializeModelInfo();
        }
    }

    // Initialize when document is ready
    initializeWhenResponsesVisible();
});
