Feature: Rules start on events
  In order to have the hub react when something happens
  As the owner
  I want my rules to start on the events of their type

  Rules:
    - An event starts every rule that is on and starts on its type; a rule that is off does not start.
    - A rule starts at most once for an event, however often the event is delivered.
    - The event is what the run knows as trigger: its type, id, subject and data.
    - An event also ends the waits it matches (see Run a rule's steps).

  Background:
    Given the services publish "activities.activity.*"
    And the services offer "activities_get" with the inputs "id: ID!"
    And the tool "activities_get" answers:
      """
      activity: { id: a1, name: Morning ride }
      """
    And the owner has the rule "Read new activities":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - call: activities_get
          inputs: { id: "{{ trigger.data.id }}" }
      """

  Scenario: An event starts the rules on its type
    When the event "activities.activity.imported" arrives with:
      """
      id: a1
      """
    Then the event started 1 run
    And "activities_get" was called with:
      """
      id: a1
      """
    And the run succeeded

  Scenario: An event of another type starts nothing
    When the event "activities.activity.renamed" arrives with:
      """
      id: a1
      """
    Then the event started 0 runs
    And "activities_get" was not called

  Scenario: A rule that is off does not start
    Given the rule "Read new activities" is off
    When the event "activities.activity.imported" arrives with:
      """
      id: a1
      """
    Then the event started 0 runs

  Scenario: The same event twice starts the rule once
    When the event "activities.activity.imported" arrives with:
      """
      id: a1
      """
    And the event "activities.activity.imported" arrives again
    Then the rule "Read new activities" ran 1 time
