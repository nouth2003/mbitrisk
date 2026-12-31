<?php

class RecommendationPromptBuilder
{
    public static function buildInitialUserMessage(string $contextContent): string
    {
        $content = "The organization you have been hired to assist has been asked a series of questions to determine which frameworks are relevant for their GRC program.  What follows is a list of questions they were asked and the answers that they provided.\n";
        $content .= $contextContent;
        $content .= "
        I would like you to:
        * Read through the list of questions and answers and make note of any key insights or data
        * Consider additional data points from your knowledge base or critiques of the data
        * Provide advice and guidance on what activities they should be doing to improve their GRC program
        * Provide advice and guidance on specific frameworks they should consider along with justification as to why
        * Provide any concerns about their current GRC program along with recommendations for improvement
        * Tie your responses back to how they answered the questions and provide justification for any suggestions that you make
        * Phrase the output like you are directly advising the end user
        * Skip the preamble and provide just the output
        
        Think about this step-by-step. 
    ";

        return $content;
    }

    public static function buildCritiqueUserMessage(): string
    {
        return 'Critique the above output, how could this be improved?';
    }

    public static function buildRefinementUserMessage(): string
    {
        return "
                    I would like you to:
                    * Improve the output by taking action on these suggestions
                    * The results should include sections for Executive Summary, Key Insights and Data Points, Prioritized Activities for Improving GRC Program, Relevant Compliance Frameworks and Justifications, Concerns and Recommendations for Improvement and Conclusion
                    * The Key Insights and Data Points should contain a table with columns for 'Data Point' and 'Implication'
                    * The Relevant Compliance Frameworks and Justifications should contain a table with columns for 'Framework' and 'Justification'
                    * Populate all data tables in the output and apply the class 'table table-bordered table-striped table-condensed' to the table tags
                    * Apply the class 'card-title' to the h4 tags
                    * Skip the preamble and provide just the output
                    * Provide the output as HTML code, without the html, head or body tags, for display as content in an existing web page
                ";
    }

    public static function buildInitialMessages(string $contextContent): array
    {
        return [
            [
                'role' => 'user',
                'content' => self::buildInitialUserMessage($contextContent),
            ],
        ];
    }
}
