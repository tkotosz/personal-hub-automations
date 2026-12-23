Feature: Ask the owner
  In order to decide what a rule or an agent can't decide for me
  As the owner
  I want a question with choices, and my answer to take effect at once

  Rules:
    - A question has 1 to 5 choices. Each has a label and the steps it runs, written like a rule's steps;
      a choice without steps only keeps the answer.
    - Asking does not hold up the rule's run. The answer starts a run of its own.
    - The chosen steps use what was known when the question was asked. A value is never read as a
      reference again.
    - A question is checked when it is asked, as a rule is. A choice cannot ask again.
    - Only the owner answers, and only once. A button of the notification answers with its own key.
    - When the chosen steps fail, or may have failed, the question is open again, with the error.
    - A question with a key is asked once for that key by the same asker.
    - A question may expire, and the owner or the agent that asked may withdraw it. An agent sees and
      withdraws only its own.
    - The notification has a button for each choice when there are at most two and none deletes. It is
      withdrawn once the question is settled elsewhere.

  Background:
    Given the services publish "mail.message.received"
    And the services offer "mail_get" with the inputs "messageId: ID!"
    And the services offer the writing tool "mail_update" with the inputs "messageId: ID!, inbox: Boolean, note: String"
    And the services offer the destructive tool "mail_trash" with the inputs "messageId: ID!"
    And the tool "mail_get" answers:
      """
      message: { from: water@example.com, amount: 5120 }
      """
    And the owner has the rule "Water bill":
      """
      trigger: { event: mail.message.received }
      steps:
        - id: mail
          call: mail_get
          inputs: { messageId: "{{ trigger.data.id }}" }
        - ask:
            question: "The water bill is {{ steps.mail.message.amount }}. Archive it?"
            text: "{{ trigger.data.subject }}"
            link: /mail
            choices:
              - label: Archive it
                do:
                  - call: mail_update
                    inputs: { messageId: "{{ trigger.data.id }}", inbox: false, note: "{{ trigger.data.subject }}" }
              - label: Leave it
      """

  Scenario: The answer does what its choice says, long after the question
    When the event "mail.message.received" arrives with:
      """
      { id: m1, subject: "Bill {{ steps.mail.message.from }}" }
      """
    Then the run succeeded
    And the owner is asked "The water bill is 5120. Archive it?"
    And the owner is notified "The water bill is 5120. Archive it?": "Bill {{ steps.mail.message.from }}"
    And "mail_update" was not called
    And the choice "Archive it" shows that "mail_update" is given:
      """
      { messageId: m1, inbox: false, note: "Bill {{ steps.mail.message.from }}" }
      """
    When 20 days pass
    And the owner answers "Archive it"
    And the worker takes up the runs
    Then "mail_update" was called with:
      """
      { messageId: m1, inbox: false, note: "Bill {{ steps.mail.message.from }}" }
      """
    And the question is answered with "Archive it"
    And its notification is withdrawn

  Scenario: A choice without steps only keeps the answer
    Given the event "mail.message.received" arrived with:
      """
      { id: m1, subject: Water }
      """
    When the owner answers "Leave it", adding "I pay it by hand"
    And the worker takes up the runs
    Then the question is answered with "Leave it"
    And the owner added "I pay it by hand"
    And "mail_update" was not called

  Scenario: An answer counts once
    Given the event "mail.message.received" arrived with:
      """
      { id: m1, subject: Water }
      """
    When the owner answers "Archive it"
    And the owner answers "Archive it" again
    Then the answer is refused: "It was settled already."
    When the worker takes up the runs
    Then "mail_update" was called 1 times

  Scenario: Only the owner answers
    Given the event "mail.message.received" arrived with:
      """
      { id: m1, subject: Water }
      """
    When an agent answers "Archive it"
    Then the answer is refused: "Only the owner answers, in the admin app."

  Scenario: A button of the notification answers with its key
    Given the event "mail.message.received" arrived with:
      """
      { id: m1, subject: Water }
      """
    Then the notification has the buttons "Archive it, Leave it"
    When the owner answers "Archive it" by a link with another key
    Then the answer is refused: "This link is not from its notification. Answer it on its page."
    When the owner answers "Archive it" by its button
    Then the question is answered with "Archive it"
    And its notification is not withdrawn

  Scenario: What fails is asked again
    Given the event "mail.message.received" arrived with:
      """
      { id: m1, subject: Water }
      """
    And the tool "mail_update" answers the userError "NOT_FOUND" once
    When the owner answers "Archive it"
    And the worker takes up the runs
    Then the question is open again: "Step do1: NOT_FOUND: refused"
    And the owner is notified "Did not work: The water bill is 5120. Archive it?"
    Given the tool "mail_update" answers:
      """
      message: { id: m1 }
      """
    When the owner answers "Archive it"
    And the worker takes up the runs
    Then the question is answered with "Archive it"

  Scenario: What may have failed is not repeated by itself
    Given the event "mail.message.received" arrived with:
      """
      { id: m1, subject: Water }
      """
    And the tool "mail_update" cannot be run
    When the owner answers "Archive it"
    And the worker takes up the runs
    And 60 minutes pass
    Then the question is open again: "It may have worked: check it before you choose again."
    And "mail_update" was called 1 times

  Scenario: A question expires
    Given the owner has the rule "Short":
      """
      trigger: { event: mail.message.received }
      steps:
        - check: [{ value: "{{ trigger.data.id }}", equals: m2 }]
        - ask: { question: Today only?, expiresIn: 2h, choices: [{ label: "Yes" }] }
      """
    When the event "mail.message.received" arrives with:
      """
      { id: m2, subject: Water }
      """
    And 3 hours pass
    Then the question "Today only?" is expired

  Scenario: An agent asks once for a key, and may propose what only the owner may do
    When the agent "claude" asks:
      """
      question: Delete the old newsletter?
      key: newsletter
      choices:
        - label: Delete it
          do: [{ call: mail_trash, inputs: { messageId: m7 }, allowDestructive: true }]
        - label: Keep it
      """
    And the agent "claude" asks:
      """
      question: Delete the old newsletter now?
      key: newsletter
      choices: [{ label: "Yes" }]
      """
    Then the owner is asked "Delete the old newsletter?"
    And the owner is notified only once
    And the notification has no buttons
    When the owner answers "Delete it"
    And the worker takes up the runs
    Then "mail_trash" was called with:
      """
      { messageId: m7 }
      """

  Scenario: An agent withdraws only its own question
    Given the agent "claude" asks:
      """
      { question: Which one?, choices: [{ label: Red }, { label: Blue }] }
      """
    When the agent "gemini" withdraws it
    Then the answer is refused: "No such decision."
    When the agent "claude" withdraws it
    Then the question "Which one?" is withdrawn
    And its notification is withdrawn

  Scenario Outline: A question that could not take effect is refused
    When the agent "claude" asks:
      """
      question: Do it?
      choices: [{ label: "Yes", do: [<step>] }]
      """
    Then the question is refused: "<problem>"

    Examples:
      | step                                                              | problem                                                                            |
      | { call: mail_vanish }                                             | No service offers the tool mail_vanish.                                            |
      | { call: mail_trash, inputs: { messageId: m1 } }                   | mail_trash is destructive: the step runs it only with allowDestructive: true.      |
      | { call: mail_get, inputs: { messageId: "{{ steps.mail.id }}" } }  | The reference {{ steps.mail.id }} refers to a step that does not come before this one. |
      | { ask: { question: Sure?, choices: [{ label: "Yes" }] } }         | A choice cannot ask again.                                                         |
